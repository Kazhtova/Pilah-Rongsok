<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Enums\OrderStatus;
use App\Enums\OrderType; // Pastikan kamu membuat enum ini juga

class Order extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'status' => OrderStatus::class,
        'order_type' => OrderType::class,
        'auction_ends_at' => 'datetime',
        'anti_sniping_enabled' => 'boolean',
        'estimated_weight' => 'decimal:2',
        'actual_weight' => 'decimal:2',
        'total_price' => 'decimal:2',
        'base_price' => 'decimal:2',
        'photos'           => 'array',
    ];

    public function creator()
        {
            return $this->belongsTo(User::class, 'creator_id');
        }
    
        /**
         * Relasi ke user yang mengambil pesanan/memenangkan lelang/menerima hibah
         */
        public function taker()
        {
            return $this->belongsTo(User::class, 'taker_id');
        }
    
        public function category()
        {
            return $this->belongsTo(Category::class);
        }
    
        public function bids()
        {
            return $this->hasMany(Bid::class);
        }

        public function creatorGroup()
        {
            return $this->belongsTo(Group::class, 'creator_group_id');
        }
        
        public function takerGroup()
        {
            return $this->belongsTo(Group::class, 'taker_group_id');
        }
}