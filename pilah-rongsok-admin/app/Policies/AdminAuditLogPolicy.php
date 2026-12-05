<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\AdminAuditLog;

class AdminAuditLogPolicy
{
    public function viewAny(Admin $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function view(Admin $user, AdminAuditLog $log): bool
    {
        return $user->isSuperAdmin();
    }

    public function create(Admin $user): bool
    {
        return false;
    }

    public function update(Admin $user, AdminAuditLog $log): bool
    {
        return false;
    }

    public function delete(Admin $user, AdminAuditLog $log): bool
    {
        return false;
    }
}