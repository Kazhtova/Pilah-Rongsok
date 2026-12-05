<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('creator_group_id')
                ->nullable()
                ->after('creator_id')
                ->constrained('groups')
                ->nullOnDelete();

            $table->foreignId('taker_group_id')
                ->nullable()
                ->after('taker_id')
                ->constrained('groups')
                ->nullOnDelete();

            $table->index(['creator_group_id', 'status']);
            $table->index(['taker_group_id', 'status']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            if (Schema::hasTable('transactions')) {
                $table->foreignId('group_id')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('groups')
                    ->nullOnDelete();

                $table->index(['group_id', 'created_at']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('creator_group_id');
            $table->dropConstrainedForeignId('taker_group_id');
        });

        if (Schema::hasTable('transactions') && Schema::hasColumn('transactions', 'group_id')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('group_id');
            });
        }
    }
};