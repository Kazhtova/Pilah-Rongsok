<?php

namespace App\Models;

use App\Enums\GroupMemberRole;
use Illuminate\Database\Eloquent\Model;

class GroupMember extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'member_role' => GroupMemberRole::class,
        'joined_at'   => 'datetime',
    ];

    public function group()
    {
        return $this->belongsTo(Group::class, 'group_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}