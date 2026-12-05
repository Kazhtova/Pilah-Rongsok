<?php

namespace App\Console\Commands;

use App\Services\AuctionService;
use Illuminate\Console\Command;

class CloseExpiredAuctionsCommand extends Command
{
    protected $signature = 'auctions:close-expired';

    protected $description = 'Menutup otomatis seluruh ruang lelang yang telah melewati batas waktu berakhir';

    public function handle(AuctionService $auctionService): int
    {
        $closedCount = $auctionService->closeAllExpiredAuctions();

        if ($closedCount > 0) {
            $this->info("Berhasil menutup {$closedCount} lelang yang telah berakhir.");
        }

        return self::SUCCESS;
    }
}