<?php

namespace App\Models;

use App\Enums\AdminRole;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class Admin extends Authenticatable implements FilamentUser
{
    use Notifiable;

    protected $table = 'admins';

    protected $fillable = [
        'name',
        'email',
        'password',
        'admin_role',
        'is_active',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'password'      => 'hashed',
            'admin_role'    => AdminRole::class,
            'is_active'     => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_active === true
            && in_array($this->admin_role, [AdminRole::SUPER_ADMIN, AdminRole::OPERATOR], true);
    }

    public function isSuperAdmin(): bool
    {
        return $this->admin_role === AdminRole::SUPER_ADMIN;
    }

    public function isOperator(): bool
    {
        return $this->admin_role === AdminRole::OPERATOR;
    }
}