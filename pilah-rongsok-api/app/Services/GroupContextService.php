<?php

namespace App\Services;

use App\Enums\KycStatus;
use App\Enums\UserRole;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\User;
use Illuminate\Http\Request;

class GroupContextService
{
    /**
     * Mengambil model Group jika request menyertakan group_id.
     *
     * @param  bool  $requireVerified  Wajib true untuk transaksi/topup; false jika sekadar cek saldo/riwayat kelompok.
     */
    public function resolveGroup(Request $request, bool $requireVerified = true): ?Group
    {
        $groupId = $request->input('group_id') ?? $request->query('group_id');

        if (blank($groupId)) {
            return null;
        }

        $user = $request->user();

        if ($user->role !== UserRole::WARGA) {
            abort(403, 'Hanya akun ber-role Warga yang dapat bertindak atas nama kelompok.');
        }

        $group = Group::findOrFail((int) $groupId);

        $isMember = GroupMember::where('group_id', $group->id)
            ->where('user_id', $user->id)
            ->exists();

        if (!$isMember) {
            abort(403, 'Anda bukan anggota terdaftar dari kelompok ini.');
        }

        if ($requireVerified && (!$group->is_verified || $group->kyc_status !== KycStatus::APPROVED)) {
            abort(403, 'Dokumen legalitas kelompok belum disetujui Admin sehingga belum dapat bertransaksi.');
        }

        return $group;
    }
}