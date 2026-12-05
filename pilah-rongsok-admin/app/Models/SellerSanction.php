<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SellerSanction extends Model
{
    protected $fillable = ['user_id', 'objection_streak', 'blocked_until'];

    protected $casts = [
        'blocked_until' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}