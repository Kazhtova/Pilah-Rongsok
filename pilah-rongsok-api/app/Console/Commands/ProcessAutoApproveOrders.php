<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TransactionType;
use App\Models\Group;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\User;
use App\Services\SanctionService;
use App\Services\WalletService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProcessAutoApproveOrders extends Command
{
    protected $signature = 'orders:auto-approve';
    protected $description = 'Proses persetujuan atau pembatalan otomatis setelah 24 jam ditimbang (FR-F9)';

    public function handle(WalletService $walletService, SanctionService $sanctionService): int
    {
        $approved = 0;
        $canceled = 0;

        Order::where('status', OrderStatus::ACCEPTED->value)
            ->whereNotNull('actual_weight')
            ->where('weighed_at', '<=', now()->subHours(24))
            ->chunkById(200, function ($orders) use ($walletService, $sanctionService, &$approved, &$canceled) {
                foreach ($orders as $order) {
                    $result = $this->processOrder((int) $order->id, $walletService, $sanctionService);

                    if ($result === 'approved') {
                        $approved++;
                    } elseif ($result === 'canceled') {
                        $canceled++;
                    }
                }
            });

        $this->info("Auto-approve selesai: {$approved} disetujui, {$canceled} dibatalkan.");

        return self::SUCCESS;
    }

    private function processOrder(int $orderId, WalletService $walletService, SanctionService $sanctionService): ?string
    {
        return DB::transaction(function () use ($orderId, $walletService, $sanctionService) {
            $order = Order::where('id', $orderId)->lockForUpdate()->first();

            if (!$order || $order->status !== OrderStatus::ACCEPTED || is_null($order->actual_weight)) {
                return null;
            }

            [$creator, $taker, $creatorGroup, $takerGroup] = $this->lockParties($order);

            $estimatedWeight = (float) $order->estimated_weight;
            $deviation       = $estimatedWeight > 0
                ? abs((float) $order->actual_weight - $estimatedWeight) / $estimatedWeight
                : 0.0;

            $heldAmount = $this->activeHeldEscrow($order->id);

            if ($deviation > 0.30) {
                $order->update([
                    'status'             => OrderStatus::CANCELED->value,
                    'canceled_by'        => null,
                    'cancel_reason_code' => 'auto_cancel_deviation',
                    'cancel_reason'      => 'Dibatalkan otomatis: berat menyimpang lebih dari 30%',
                ]);

                if ($taker && $heldAmount > 0) {
                    $walletService->releaseEscrow(
                        $taker,
                        $order,
                        $heldAmount,
                        'Refund 100% (Auto Cancel Deviasi) #' . $order->id,
                        $takerGroup
                    );
                }

                return 'canceled';
            }

            if (!$creator) {
                return null;
            }

            $this->releasePayout($order, $creator, $taker, $creatorGroup, $takerGroup, $heldAmount, $walletService);

            $order->update(['status' => OrderStatus::COMPLETED->value]);

            if (!$creatorGroup) {
                $sanctionService->resetObjection($creator);
            }

            return 'approved';
        });
    }

    /**
     * Kunci baris pihak terkait (user & kelompok) dari ID terkecil agar konsisten dengan approveAndSettle.
     */
    private function lockParties(Order $order): array
    {
        $userIds = array_values(array_unique(array_filter([
            $order->creator_id,
            $order->taker_id,
        ])));
        sort($userIds);

        $users = User::whereIn('id', $userIds)->lockForUpdate()->get()->keyBy('id');

        $groupIds = array_values(array_unique(array_filter([
            $order->creator_group_id,
            $order->taker_group_id,
        ])));
        sort($groupIds);

        $groups = !empty($groupIds)
            ? Group::whereIn('id', $groupIds)->lockForUpdate()->get()->keyBy('id')
            : collect();

        return [
            $order->creator_id ? $users->get($order->creator_id) : null,
            $order->taker_id ? $users->get($order->taker_id) : null,
            $order->creator_group_id ? $groups->get($order->creator_group_id) : null,
            $order->taker_group_id ? $groups->get($order->taker_group_id) : null,
        ];
    }

    private function releasePayout(
        Order $order,
        User $creator,
        ?User $taker,
        ?Group $creatorGroup,
        ?Group $takerGroup,
        float $heldAmount,
        WalletService $walletService
    ): void {
        $orderType = $order->order_type->value;

        if ($orderType === OrderType::JUAL_BELI->value) {
            $totalPrice = (float) $order->total_price;

            if ($totalPrice <= 0) {
                return;
            }

            if ($totalPrice <= $heldAmount) {
                $walletService->releaseEscrow(
                    $creator,
                    $order,
                    $totalPrice,
                    'Pembayaran rongsok #' . $order->id,
                    $creatorGroup
                );

                $excess = round($heldAmount - $totalPrice, 2);
                if ($excess > 0 && $taker) {
                    $walletService->releaseEscrow(
                        $taker,
                        $order,
                        $excess,
                        'Kembalian escrow #' . $order->id,
                        $takerGroup
                    );
                }

                return;
            }

            $shortfall = round($totalPrice - $heldAmount, 2);
            if ($shortfall > 0 && $taker) {
                $walletService->holdEscrow(
                    $taker,
                    $order,
                    $shortfall,
                    'Tambahan escrow untuk selisih berat #' . $order->id,
                    $takerGroup
                );
            }

            $walletService->releaseEscrow(
                $creator,
                $order,
                $totalPrice,
                'Pembayaran rongsok (penyesuaian berat) #' . $order->id,
                $creatorGroup
            );

            return;
        }

        if ($orderType === OrderType::LELANG->value) {
            $payout = (float) $order->total_price > 0 ? (float) $order->total_price : $heldAmount;

            if ($payout > 0) {
                $walletService->releaseEscrow(
                    $creator,
                    $order,
                    $payout,
                    'Pembayaran hasil lelang #' . $order->id,
                    $creatorGroup
                );
            }
        }
    }

    private function activeHeldEscrow(int $orderId): float
    {
        $totalHold = abs((float) Transaction::where('order_id', $orderId)
            ->where('type', TransactionType::ESCROW_HOLD->value)
            ->sum('amount'));

        $totalRelease = abs((float) Transaction::where('order_id', $orderId)
            ->where('type', TransactionType::ESCROW_RELEASE->value)
            ->sum('amount'));

        return max(0.0, round($totalHold - $totalRelease, 2));
    }
}
