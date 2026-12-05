<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserPin extends Model
{
    protected $fillable = [
        'user_id',
        'pin_hash',
        'pin_must_change',
    ];

    // Tambahkan 2 baris ini agar Eloquent tidak mencari kolom 'id'
    protected $primaryKey = 'user_id';
    public $incrementing = false;

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}