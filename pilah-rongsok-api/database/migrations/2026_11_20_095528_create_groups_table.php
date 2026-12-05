<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leader_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->string('name');
            $table->string('institution_type', 100)->default('karang_taruna'); // karang_taruna, bank_sampah, komunitas, lainnya
            $table->text('address_notes')->nullable();
            $table->string('kyc_document_url', 500)->nullable();
            $table->string('kyc_status', 30)->default('unverified'); // unverified, pending, approved, rejected
            $table->text('kyc_rejection_reason')->nullable();
            $table->boolean('is_verified')->default(false);
            $table->decimal('wallet_balance', 15, 2)->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['kyc_status', 'is_verified']);
        });

        // Tambahkan kolom spasial PostGIS untuk titik lokasi sekretariat/basecamp kelompok
        DB::statement('ALTER TABLE groups ADD COLUMN base_location geography(Point, 4326) NULL');
        DB::statement('CREATE INDEX groups_base_location_gist ON groups USING GIST (base_location)');
    }

    public function down(): void
    {
        Schema::dropIfExists('groups');
    }
};