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
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('weighed_at')->nullable()->after('actual_weight');
            $table->index(['status', 'weighed_at']); // Indeks untuk job persetujuan otomatis[cite: 7]
        });
    }
    
    public function down()
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['status', 'weighed_at']);
            $table->dropColumn('weighed_at');
        });
    }
};
