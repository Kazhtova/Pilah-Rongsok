<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warga_id')->constrained('users')->onDelete('restrict'); // Penjual/Pemilik
            $table->foreignId('mitra_id')->nullable()->constrained('users')->onDelete('restrict'); // Pembeli/Pemenang
            $table->foreignId('category_id')->constrained('categories')->onDelete('restrict');
            
            $table->enum('order_type', ['jual_beli', 'hibah', 'lelang']);
            $table->enum('status', ['pending', 'bidding_active', 'escrow_locked', 'accepted', 'completed', 'canceled'])->default('pending');
            
            $table->string('photo_url')->nullable();
            $table->decimal('base_price', 12, 2)->nullable(); // Harga dasar lelang
            $table->decimal('bid_increment', 12, 2)->nullable();
            $table->timestamp('auction_ends_at')->nullable();
            
            $table->decimal('estimated_weight', 8, 2)->nullable();
            $table->decimal('actual_weight', 8, 2)->nullable();
            $table->decimal('price_per_kg_snapshot', 10, 2)->nullable();
            $table->decimal('total_price', 12, 2)->nullable();
            
            $table->geography('pickup_location', 'Point', 4326)->nullable();
            $table->text('address_notes')->nullable();
            
            $table->foreignId('canceled_by')->nullable()->constrained('users')->onDelete('restrict');
            $table->text('cancel_reason')->nullable();
            $table->string('cancel_reason_code')->nullable();
            $table->string('weighing_photo_url')->nullable();
        
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
