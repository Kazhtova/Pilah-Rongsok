<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Models\Bid;
use App\Models\Order;
use Exception;
use Illuminate\Support\Facades\DB;

class AuctionService
{
    /**
     * Menutup lelang (baik otomatis saat waktu habis maupun Early Close oleh pembuat lelang).
     */
    public function closeExpiredAuction(int $orderId, bool $isEarlyClose = false): array
    {
        return DB::transaction(function () use ($orderId, $isEarlyClose) {
            $order = Order::where('id', $orderId)
                ->lockForUpdate()
                ->firstOrFail();

            $orderType = is_object($order->order_type) ? $order->order_type->value : $order->order_type;
            if ($orderType !== OrderType::LELANG->value) {
                throw new Exception('Pesanan ini bukan merupakan transaksi lelang.');
            }

            $statusValue = is_object($order->status) ? $order->status->value : $order->status;

            // Idempotency guard untuk worker/scheduler otomatis
            if ($statusValue !== OrderStatus::BIDDING_ACTIVE->value) {
                if (!$isEarlyClose) {
                    return [
                        'won'      => !is_null($order->taker_id),
                        'order_id' => $order->id,
                    ];
                }

                throw new Exception('Lelang sudah ditutup atau pemenang telah ditetapkan sebelumnya.');
            }

            // Jika bukan Early Close, pastikan waktu lelang memang sudah berakhir
            if (!$isEarlyClose && $order->auction_ends_at && now()->lt($order->auction_ends_at)) {
                throw new Exception('Waktu lelang belum berakhir.');
            }

            $winningBid = Bid::where('order_id', $order->id)
                ->orderByDesc('bid_amount')
                ->orderBy('id')
                ->first();

            // Jika pembuat mencoba Early Close saat belum ada penawaran masuk
            if ($isEarlyClose && !$winningBid) {
                throw new Exception('Belum ada penawaran masuk. Lelang kosong tidak dapat ditutup lebih awal; gunakan fitur hapus lelang jika ingin membatalkan.');
            }

            if (!$winningBid) {
                $order->status             = OrderStatus::CANCELED->value;
                $order->cancel_reason_code = 'auction_expired_no_bids';
                $order->cancel_reason      = 'Lelang berakhir tanpa ada penawaran masuk.';
                $order->save();

                return [
                    'won'      => false,
                    'order_id' => $order->id,
                ];
            }

            // Tetapkan penawar tertinggi (personal maupun kelompok) sebagai pemenang & hentikan sisa waktu lelang
            $order->taker_id       = $winningBid->taker_id;
            $order->taker_group_id = $winningBid->group_id;
            $order->total_price    = $winningBid->bid_amount;
            $order->status         = OrderStatus::ACCEPTED->value;

            if ($isEarlyClose) {
                $order->auction_ends_at = now();
            }

            $order->save();

            return [
                'won'      => true,
                'order_id' => $order->id,
            ];
        });
    }

    /**
     * Menutup seluruh ruang lelang yang sudah melewati batas waktu (dipanggil oleh Scheduler Command).
     */
    public function closeAllExpiredAuctions(): int
    {
        $expiredIds = Order::where('order_type', OrderType::LELANG->value)
            ->where('status', OrderStatus::BIDDING_ACTIVE->value)
            ->where('auction_ends_at', '<=', now())
            ->pluck('id');

        $closedCount = 0;

        foreach ($expiredIds as $id) {
            $this->closeExpiredAuction((int) $id, false);
            $closedCount++;
        }

        return $closedCount;
    }
}