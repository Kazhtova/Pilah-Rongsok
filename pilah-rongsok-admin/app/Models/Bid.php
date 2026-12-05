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
        'taker_id', // Diubah dari mitra_id
        'bid_amount',
        'is_winner',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Relasi ke user yang melakukan penawaran (Bisa Warga, Mitra, atau Kelompok)
     */
    public function taker()
    {
        return $this->belongsTo(User::class, 'taker_id');
    }
}