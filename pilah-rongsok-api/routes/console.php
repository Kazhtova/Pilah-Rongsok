<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule; // 1. Tambahkan ini

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 2. Tambahkan scheduler untuk mengeksekusi otomatisasi pesanan (FR-F9)
Schedule::command('orders:auto-approve')
    ->everyMinute()
    ->withoutOverlapping();
Schedule::command('auctions:close-expired')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();