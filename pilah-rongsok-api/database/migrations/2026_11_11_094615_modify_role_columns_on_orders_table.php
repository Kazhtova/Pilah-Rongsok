<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('orders', function (Blueprint $table) {
            // Hapus foreign key dan kolom lama
            $table->dropForeign(['warga_id']);
            $table->dropForeign(['mitra_id']);
            $table->dropColumn(['warga_id', 'mitra_id']);

            // Tambahkan kolom fleksibel baru
            $table->foreignId('creator_id')->after('id')->constrained('users')->onDelete('cascade');
            $table->foreignId('taker_id')->nullable()->after('creator_id')->constrained('users')->onDelete('set null');
        });
    }

    public function down()
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['creator_id']);
            $table->dropForeign(['taker_id']);
            $table->dropColumn(['creator_id', 'taker_id']);

            $table->foreignId('warga_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('mitra_id')->nullable()->constrained('users')->onDelete('set null');
        });
    }
};