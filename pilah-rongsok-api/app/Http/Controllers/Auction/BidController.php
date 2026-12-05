<?php

namespace App\Http\Controllers\Auction;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Jobs\CloseAuctionJob;
use App\Models\Bid;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\User;
use App\Services\GroupContextService;
use App\Services\WalletService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

class BidController extends Controller
{
    protected WalletService $walletService;
    protected GroupContextService $groupContext;

    public function __construct(WalletService $walletService, GroupContextService $groupContext)
    {
        $this->walletService = $walletService;
        $this->groupContext  = $groupContext;
    }

    public function placeBid(Request $request, $orderId)
    {
        $request->validate([
            'bid_amount' => 'required|numeric|min:1',
            'group_id'   => 'nullable|integer|exists:groups,id',
        ]);

        $group = $this->groupContext->resolveGroup($request, requireVerified: true);

        $orderCheck = Order::where('id', $orderId)
            ->where('status', OrderStatus::BIDDING_ACTIVE->value)
            ->firstOrFail();

        if ($group === null) {
            $this->authorize('accept', $orderCheck);

            if (!is_null($orderCheck->creator_group_id) && GroupMember::where('group_id', $orderCheck->creator_group_id)->where('user_id', $request->user()->id)->exists()) {
                return response()->json([
                    'message' => 'Anda tidak dapat menawar lelang yang dibuat oleh kelompok Anda sendiri.',
                ], 403);
            }
        } elseif ((int) $orderCheck->creator_group_id === (int) $group->id) {
            return response()->json([
                'message' => 'Kelompok tidak dapat menawar lelang yang dibuat oleh kelompok sendiri.',
            ], 403);
        }

        try {
            $extendedEndsAt = null;

            $bid = DB::transaction(function () use ($request, $orderId, $group, &$extendedEndsAt) {
                // 1. Lock baris lelang
                $order = Order::where('id', $orderId)
                    ->where('status', OrderStatus::BIDDING_ACTIVE->value)
                    ->lockForUpdate()
                    ->firstOrFail();

                // 2. Cek waktu lelang
                if (now()->greaterThanOrEqualTo($order->auction_ends_at)) {
                    throw new Exception("Lelang sudah ditutup.");
                }

                // 3. Cek tawaran tertinggi sebelumnya (baik personal maupun kelompok yang sama)
                $previousHighestBid = Bid::where('order_id', $order->id)
                    ->orderByDesc('bid_amount')
                    ->first();

                if ($previousHighestBid) {
                    $isSameGroup = $group !== null && (int) $previousHighestBid->group_id === (int) $group->id;
                    $isSameUser  = $group === null && is_null($previousHighestBid->group_id) && (int) $previousHighestBid->taker_id === (int) $request->user()->id;

                    if ($isSameGroup || $isSameUser) {
                        throw new Exception($group !== null
                            ? "Kelompok Anda sudah menjadi penawar tertinggi saat ini."
                            : "Anda sudah menjadi penawar tertinggi saat ini.");
                    }
                }

                $highestAmount = $previousHighestBid ? (float) $previousHighestBid->bid_amount : (float) $order->base_price;
                $minimumBid    = $previousHighestBid ? ($highestAmount + (float) $order->bid_increment) : (float) $order->base_price;

                if ((float) $request->bid_amount < $minimumBid) {
                    throw new Exception("Tawaran harus minimal Rp " . number_format($minimumBid, 0, ',', '.'));
                }

                // 4. Kunci baris User & Group secara berurutan (ID terkecil -> terbesar) untuk mencegah deadlock
                $userIds = [$request->user()->id];
                if ($previousHighestBid && $previousHighestBid->taker_id) {
                    $userIds[] = $previousHighestBid->taker_id;
                }
                $userIds = array_values(array_unique($userIds));
                sort($userIds);

                $lockedUsers = User::whereIn('id', $userIds)->lockForUpdate()->get()->keyBy('id');
                $bidder      = $lockedUsers[$request->user()->id];

                $groupIds = [];
                if ($group !== null) {
                    $groupIds[] = $group->id;
                }
                if ($previousHighestBid && $previousHighestBid->group_id) {
                    $groupIds[] = $previousHighestBid->group_id;
                }
                $groupIds = array_values(array_unique($groupIds));
                sort($groupIds);

                $lockedGroups = !empty($groupIds)
                    ? Group::whereIn('id', $groupIds)->lockForUpdate()->get()->keyBy('id')
                    : collect();

                $bidderGroup = $group !== null ? $lockedGroups->get($group->id) : null;

                // 5. Kembalikan escrow penawar tertinggi sebelumnya (Outbid Refund) ke dompet kelompok atau pribadi
                if ($previousHighestBid) {
                    $previousBidder      = $lockedUsers[$previousHighestBid->taker_id];
                    $previousBidderGroup = $previousHighestBid->group_id
                        ? $lockedGroups->get($previousHighestBid->group_id)
                        : null;

                    $this->walletService->releaseEscrow(
                        $previousBidder,
                        $order,
                        (float) $previousHighestBid->bid_amount,
                        'Outbid refund lelang #' . $order->id,
                        $previousBidderGroup
                    );
                }

                // 6. Tahan escrow saldo penawar baru (dompet kelompok jika group_id dikirim, atau dompet Mitra)
                $this->walletService->holdEscrow(
                    $bidder,
                    $order,
                    (float) $request->bid_amount,
                    'Escrow tawaran lelang #' . $order->id,
                    $bidderGroup
                );

                // 7. Simpan Tawaran beserta group_id (jika menawar atas nama kelompok)
                $newBid = Bid::create([
                    'order_id'   => $order->id,
                    'taker_id'   => $bidder->id,
                    'group_id'   => $bidderGroup?->id,
                    'bid_amount' => $request->bid_amount,
                ]);

                // 8. Anti-Sniping Logic (Redis) — hanya aktif jika diaktifkan pada lelang ini
                if ((bool) $order->anti_sniping_enabled && now()->diffInMinutes($order->auction_ends_at, false) <= 5) {
                    try {
                        $redisKey     = "auction_extends:{$order->id}";
                        $extendsCount = (int) (Redis::get($redisKey) ?? 0);

                        if ($extendsCount < 3) {
                            $newEndsAt              = Carbon::parse($order->auction_ends_at)->addMinutes(5);
                            $order->auction_ends_at = $newEndsAt;
                            $order->save();
                            $extendedEndsAt = $newEndsAt;

                            Redis::incr($redisKey);
                            Redis::expire($redisKey, 86400);
                        }
                    } catch (Throwable $e) {
                        Log::warning('Anti-sniping Redis skipped due to connection error: ' . $e->getMessage(), [
                            'order_id' => $order->id,
                        ]);
                    }
                }

                return $newBid;
            });

            if ($extendedEndsAt) {
                CloseAuctionJob::dispatch($bid->order_id)->delay($extendedEndsAt);
            }

            return response()->json([
                'message' => 'Tawaran berhasil diajukan dan dana escrow ditahan!',
                'data'    => $bid->load(['taker:id,name', 'group:id,name']),
            ]);
        } catch (Exception $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }
}