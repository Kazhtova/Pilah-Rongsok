<?php

namespace App\Models;

use App\Enums\KycStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Group extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $hidden = [
        'base_location',
    ];

    protected $casts = [
        'kyc_status'     => KycStatus::class,
        'is_verified'    => 'boolean',
        'wallet_balance' => 'decimal:2',
    ];

    public function leader()
    {
        return $this->belongsTo(User::class, 'leader_id');
    }

    public function members()
    {
        return $this->hasMany(GroupMember::class, 'group_id');
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'group_members', 'group_id', 'user_id')
            ->withPivot(['id', 'member_role', 'joined_at'])
            ->withTimestamps();
    }

    public function createdOrders()
    {
        return $this->hasMany(Order::class, 'creator_group_id');
    }

    public function takenOrders()
    {
        return $this->hasMany(Order::class, 'taker_group_id');
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class, 'group_id');
    }
}