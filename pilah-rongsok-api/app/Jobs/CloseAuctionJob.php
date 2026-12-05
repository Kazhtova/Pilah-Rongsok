<?php

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\AuctionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;

class CloseAuctionJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $orderId;

    /**
     * Izinkan pelepasan ulang job (release) berkali-kali jika terjadi perpanjangan anti-sniping.
     */
    public int $tries = 20;

    public function __construct(int $orderId)
    {
        $this->orderId = $orderId;
    }

    public function handle(AuctionService $auctionService): void
    {
        $order = Order::find($this->orderId);

        if (!$order) {
            return;
        }

        $statusValue = is_object($order->status) ? $order->status->value : $order->status;
        if ($statusValue !== OrderStatus::BIDDING_ACTIVE->value) {
            return;
        }

        // Jika waktu diperpanjang oleh anti-sniping (atau dipanggil lebih awal pada driver sync),
        // tunda ulang eksekusi job menggunakan release() tanpa memicu rekursi.
        if (now()->lt($order->auction_ends_at)) {
            $delaySeconds = max(1, (int) now()->diffInSeconds($order->auction_ends_at, false));
            $this->release($delaySeconds);
            return;
        }

        $auctionService->closeExpiredAuction($this->orderId);
    }
}