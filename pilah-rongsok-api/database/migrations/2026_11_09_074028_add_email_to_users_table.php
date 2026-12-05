<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up()
    {
        Schema::table('users', function (Blueprint $table) {
            // Tambahkan email setelah phone
            $table->string('email')->unique()->nullable()->after('phone');
        });
    
        // Kita bisa menghapus tabel user_pins karena sudah tidak dipakai[cite: 46]
        Schema::dropIfExists('user_pins');
    }
    
    public function down()
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('email');
        });
    }
};
