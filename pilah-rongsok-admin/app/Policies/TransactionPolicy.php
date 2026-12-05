<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\Transaction;

class TransactionPolicy
{
    public function viewAny(Admin $user): bool
    {
        return $user->isSuperAdmin();
    }

    public function view(Admin $user, Transaction $transaction): bool
    {
        return $user->isSuperAdmin();
    }

    public function create(Admin $user): bool
    {
        return false;
    }

    public function update(Admin $user, Transaction $transaction): bool
    {
        return false;
    }

    public function delete(Admin $user, Transaction $transaction): bool
    {
        return false;
    }
}