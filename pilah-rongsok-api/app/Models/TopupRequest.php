<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TopupRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'group_id',
        'merchant_order_id',
        'duitku_reference',
        'payment_method',
        'amount',
        'fee',
        'payment_url',
        'va_number',
        'qr_string',
        'status',
        'expires_at',
        'paid_at',
    ];

    protected $casts = [
        'amount'     => 'decimal:2',
        'fee'        => 'decimal:2',
        'expires_at' => 'datetime',
        'paid_at'    => 'datetime',
    ];

    /**
     * Relasi ke pengguna yang mengajukan top-up saldo
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Relasi ke kelompok (jika top-up ditujukan untuk dompet kelompok)
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}