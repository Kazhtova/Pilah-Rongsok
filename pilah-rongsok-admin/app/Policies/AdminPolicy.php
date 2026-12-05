<?php

namespace App\Policies;

use App\Enums\AdminRole;
use App\Models\Admin;

class AdminPolicy
{
    public function viewAny(Admin $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function view(Admin $user, Admin $model): bool
    {
        return $user->isSuperAdmin();
    }

    public function create(Admin $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function update(Admin $user, Admin $model): bool
    {
        return $user->isSuperAdmin();
    }

    public function delete(Admin $user, Admin $model): bool
    {
        if (! $user->isSuperAdmin() || $user->id === $model->id) {
            return false;
        }

        if ($model->isSuperAdmin()) {
            $activeSuperAdminCount = Admin::query()
                ->where('admin_role', AdminRole::SUPER_ADMIN)
                ->where('is_active', true)
                ->count();

            if ($activeSuperAdminCount <= 1) {
                return false;
            }
        }

        return true;
    }
}