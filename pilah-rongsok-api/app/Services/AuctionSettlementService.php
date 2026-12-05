<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\Bid;
use App\Models\Order;
use Exception;
use Illuminate\Support\Facades\DB;

class AuctionSettlementService
{
    /**
     * Menutup satu ruang lelang secara atomik dan menetapkan pemenang tertinggi (jika ada).
     *
     * @param  int       $orderId
     * @param  int|null  $actorUserId  Null jika dijalankan oleh Scheduler/System
     * @return array{won: bool, order: Order}
     * @throws Exception
     */
    public function closeSingleAuction(int $orderId, ?int $actorUserId = null): array
    {
        return DB::transaction(function () use ($orderId, $actorUserId) {
            $order = Order::where('id', $orderId)
                ->where('order_type', OrderType::LELANG->value)
                ->where('status', OrderStatus::BIDDING_ACTIVE->value)
                ->lockForUpdate()
                ->first();

            if (!$order) {
                throw new Exception("Lelang #{$orderId} tidak ditemukan atau sudah ditutup.");
            }

            if (now()->lt($order->auction_ends_at)) {
                throw new Exception("Waktu lelang #{$orderId} belum berakhir.");
            }

            $winningBid = Bid::where('order_id', $order->id)
                ->orderByDesc('bid_amount')
                ->first();

            // Jika dipicu via API user (bukan system scheduler), validasi kepemilikan/pemenang
            if (!is_null($actorUserId)) {
                $isCreator = $actorUserId === (int) $order->creator_id;
                $isWinner  = $winningBid && $actorUserId === (int) $winningBid->taker_id;

                if (!$isCreator && !$isWinner) {
                    throw new Exception('Anda tidak berhak menutup lelang ini.');
                }
            }

            if (!$winningBid) {
                $order->status             = OrderStatus::CANCELED->value;
                $order->cancel_reason_code = 'auction_no_bids';
                $order->cancel_reason      = 'Lelang berakhir tanpa penawar.';
                $order->save();

                return ['won' => false, 'order' => $order];
            }

            // Dana pemenang sudah ditahan di BidController::placeBid(), tetapkan pemenang
            $order->taker_id    = $winningBid->taker_id;
            $order->total_price = $winningBid->bid_amount;
            $order->status      = OrderStatus::ACCEPTED->value;
            $order->save();

            return ['won' => true, 'order' => $order];
        });
    }
}