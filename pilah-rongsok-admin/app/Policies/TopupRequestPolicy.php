<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\TopupRequest;

class TopupRequestPolicy
{
    public function viewAny(Admin $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function view(Admin $user, TopupRequest $topupRequest): bool
    {
        return $user->isSuperAdmin();
    }

    public function create(Admin $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function update(Admin $user, TopupRequest $topupRequest): bool
    {
        return false;
    }

    public function delete(Admin $user, TopupRequest $topupRequest): bool
    {
        return false;
    }
}