<?php

namespace App\Filament\Widgets;

use App\Enums\KycStatus;
use App\Models\Order;
use App\Models\TopupRequest;
use App\Models\User;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverview extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        $totalUsers      = User::count();
        $verifiedUsers   = User::where('is_verified', true)->count();
        $pendingKyc      = User::where('kyc_status', KycStatus::PENDING)->count();
        $totalWallet     = (float) User::sum('wallet_balance');
        $totalOrders     = Order::count();
        $pendingTopups   = TopupRequest::where('status', 'pending')->count();

        return [
            Stat::make('Total Pengguna Terdaftar', number_format($totalUsers))
                ->description("{$verifiedUsers} akun telah terverifikasi")
                ->descriptionIcon(Heroicon::OutlinedUserGroup)
                ->color('info'),

            Stat::make('Antrean Verifikasi KYC', number_format($pendingKyc))
                ->description($pendingKyc > 0 ? 'Menunggu tinjauan admin' : 'Semua pengajuan selesai')
                ->descriptionIcon(Heroicon::OutlinedIdentification)
                ->color($pendingKyc > 0 ? 'warning' : 'success'),

            Stat::make('Total Saldo Dompet Beredar', 'Rp ' . number_format($totalWallet, 0, ',', '.'))
                ->description("{$pendingTopups} invoice top-up pending")
                ->descriptionIcon(Heroicon::OutlinedBanknotes)
                ->color('success'),

            Stat::make('Total Transaksi Marketplace', number_format($totalOrders))
                ->description('Jual Beli, Hibah & Lelang')
                ->descriptionIcon(Heroicon::OutlinedShoppingBag)
                ->color('primary'),
        ];
    }
}