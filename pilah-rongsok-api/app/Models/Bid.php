<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Bid extends Model
{
    use HasFactory;

    // Matikan kolom updated_at karena di database hanya ada created_at
    const UPDATED_AT = null;

    protected $fillable = [
        'order_id',
        'taker_id',
        'group_id',
        'bid_amount',
        'is_winner',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Relasi ke user yang melakukan penawaran (Bisa Warga atau Mitra)
     */
    public function taker()
    {
        return $this->belongsTo(User::class, 'taker_id');
    }

    /**
     * Relasi ke kelompok (Bank Sampah / Institusi) jika penawaran dilakukan atas nama kelompok
     */
    public function group()
    {
        return $this->belongsTo(Group::class, 'group_id');
    }
}