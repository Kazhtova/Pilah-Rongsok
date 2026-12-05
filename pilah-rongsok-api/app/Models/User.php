<?php

namespace App\Models;

use App\Enums\KycStatus;
use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'phone',
        'email',
        'role',
        'requested_role',
        'kyc_document_url',
        'kyc_status',
        'is_verified',
        'default_address_notes',
    ];

    protected $casts = [
        'role'           => UserRole::class,
        'kyc_status'     => KycStatus::class,
        'is_verified'    => 'boolean',
        'wallet_balance' => 'decimal:2',
    ];

    public function isEligibleForTransaction(): bool
    {
        if ($this->role === UserRole::WARGA) {
            return $this->is_verified === true;
        }

        if ($this->role === UserRole::MITRA) {
            return !empty($this->kyc_document_url)
                && $this->kyc_status === KycStatus::APPROVED
                && $this->is_verified === true;
        }

        return false;
    }

    public function createdOrders()
    {
        return $this->hasMany(Order::class, 'creator_id');
    }

    public function takenOrders()
    {
        return $this->hasMany(Order::class, 'taker_id');
    }

    public function sanction()
    {
        return $this->hasOne(SellerSanction::class);
    }

    public function topupRequests()
    {
        return $this->hasMany(TopupRequest::class);
    }

    public function ledGroups()
    {
        return $this->hasMany(Group::class, 'leader_id');
    }

    public function groupMemberships()
    {
        return $this->hasMany(GroupMember::class, 'user_id');
    }

    public function groups()
    {
        return $this->belongsToMany(Group::class, 'group_members', 'user_id', 'group_id')
            ->withPivot(['id', 'member_role', 'joined_at'])
            ->withTimestamps();
    }

    public function deviceTokens()
    {
        return $this->hasMany(UserDeviceToken::class);
    }
}