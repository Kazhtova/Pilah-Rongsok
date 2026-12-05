<?php

namespace App\Models;

use App\Enums\AdminRole;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Admin extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'admin_role',
        'is_active',
        'two_factor_secret',
        'two_factor_confirmed_at',
        'two_factor_recovery_codes',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected $casts = [
        'admin_role'              => AdminRole::class,
        'is_active'               => 'boolean',
        'password'                => 'hashed',
        'two_factor_confirmed_at' => 'datetime',
        'last_login_at'           => 'datetime',
    ];

    public function auditLogs()
    {
        return $this->hasMany(AdminAuditLog::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->admin_role === AdminRole::SUPER_ADMIN;
    }
}