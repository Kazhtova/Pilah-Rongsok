<?php

namespace App\Services;

use App\Models\User;
use App\Models\SellerSanction;

class SanctionService
{
    // Tambah hitungan keberatan. Jika capai 3, beri jeda 24 jam
    public function recordObjection(User $user): void
    {
        $sanction = SellerSanction::where('user_id', $user->id)->lockForUpdate()->first();
    
        if (!$sanction) {
            $sanction = SellerSanction::create([
                'user_id'          => $user->id,
                'objection_streak' => 0,
            ]);
            $sanction = SellerSanction::where('id', $sanction->id)->lockForUpdate()->first();
        }
    
        $sanction->objection_streak += 1;
    
        if ($sanction->objection_streak >= 3) {
            $sanction->blocked_until    = now()->addHours(24);
            $sanction->objection_streak = 0;
        }
    
        $sanction->save();
    }

    // Reset streak ke 0 DAN cabut masa jeda Kartu Kuning jika transaksi sukses
    public function resetObjection(User $user): void
    {
        SellerSanction::where('user_id', $user->id)->update([
            'objection_streak' => 0,
            'blocked_until'    => null, // Cabut blokir 24 jam
        ]);
    }

    // Cek apakah user sedang dalam jeda (Kartu Kuning aktif)
    public function isBlocked(User $user): bool
    {
        $sanction = SellerSanction::where('user_id', $user->id)->first();
        return $sanction && $sanction->blocked_until && $sanction->blocked_until->isFuture();
    }
}