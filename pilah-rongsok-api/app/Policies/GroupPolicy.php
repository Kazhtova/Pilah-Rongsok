<?php

namespace App\Policies;

use App\Models\Group;
use App\Models\User;

class GroupPolicy
{
    /**
     * Hanya ketua grup yang boleh mengedit data grup.
     */
    public function update(User $user, Group $group): bool
    {
        // OPSI A: Jika tabel `groups` memiliki kolom `leader_id` atau `owner_id`
        return $group->leader_id === $user->id;

        // OPSI B: Jika status ketua disimpan di tabel pivot `group_members` (misal: role = 'leader' / 'ketua')
        // return $group->members()
        //     ->where('user_id', $user->id)
        //     ->where('role', 'leader')
        //     ->exists();
    }
}