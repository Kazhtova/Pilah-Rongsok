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
        Schema::create('topup_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            
            // ID unik dari sistem kita untuk dikirim ke Duitku (contoh: TOPUP-3-1731900123)
            $table->string('merchant_order_id', 100)->unique();
            
            // Nomor referensi transaksi yang dikembalikan oleh server Duitku
            $table->string('duitku_reference', 100)->nullable()->index();
            
            // Kode kanal pembayaran (contoh: BC = BCA VA, M2 = Mandiri VA, SP = ShopeePay/QRIS)
            $table->string('payment_method', 20);
            
            // Nominal top-up bersih yang akan masuk ke wallet_balance
            $table->decimal('amount', 15, 2);
            
            // Biaya admin gateway (jika dibebankan/dicatat terpisah)
            $table->decimal('fee', 15, 2)->default(0);
            
            // Data instruksi pembayaran dari Duitku untuk ditampilkan di aplikasi mobile
            $table->text('payment_url')->nullable();
            $table->string('va_number', 100)->nullable();
            $table->text('qr_string')->nullable();
            
            // Status siklus hidup invoice: pending, paid, expired, failed
            $table->string('status', 20)->default('pending')->index();
            
            // Batas waktu kadaluarsa invoice & waktu pelunasan aktual
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('topup_requests');
    }
};