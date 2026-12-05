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
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('institution_name')->nullable(); // Untuk peran kelompok[cite: 46]
            $table->string('phone')->unique(); // Syarat PRD: nomor HP unik
            $table->enum('role', ['warga', 'mitra', 'kelompok']);
            $table->decimal('wallet_balance', 12, 2)->default(0);
            $table->string('id_card_photo_url')->nullable(); // Untuk KYC Mitra (Signed URL)[cite: 45, 46]
            $table->enum('kyc_status', ['unverified', 'pending', 'approved', 'rejected'])->default('unverified')->nullable();
            $table->boolean('is_active')->default(true);
            
            // PostGIS geography type untuk radius meter[cite: 45, 46]
            $table->geography('default_location', 'Point', 4326)->nullable();
            $table->text('default_address_notes')->nullable();
        
            $table->timestamps();
            $table->softDeletes(); // Soft delete untuk nonaktif akun[cite: 45, 46]
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
