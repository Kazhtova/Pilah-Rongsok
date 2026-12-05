<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->dropForeign(['mitra_id']);
            $table->dropColumn(['mitra_id']);

            $table->foreignId('taker_id')->after('order_id')->constrained('users')->onDelete('cascade');
        });
    }

    public function down()
    {
        Schema::table('bids', function (Blueprint $table) {
            $table->dropForeign(['taker_id']);
            $table->dropColumn(['taker_id']);

            $table->foreignId('mitra_id')->constrained('users')->onDelete('cascade');
        });
    }
};