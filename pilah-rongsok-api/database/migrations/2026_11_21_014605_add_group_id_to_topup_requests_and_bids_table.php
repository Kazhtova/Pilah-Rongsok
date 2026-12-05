<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('topup_requests') && !Schema::hasColumn('topup_requests', 'group_id')) {
            Schema::table('topup_requests', function (Blueprint $table) {
                $table->foreignId('group_id')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('groups')
                    ->nullOnDelete();

                $table->index(['group_id', 'status']);
            });
        }

        if (Schema::hasTable('bids') && !Schema::hasColumn('bids', 'group_id')) {
            Schema::table('bids', function (Blueprint $table) {
                $table->foreignId('group_id')
                    ->nullable()
                    ->after('taker_id')
                    ->constrained('groups')
                    ->nullOnDelete();

                $table->index(['order_id', 'group_id']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('topup_requests') && Schema::hasColumn('topup_requests', 'group_id')) {
            Schema::table('topup_requests', function (Blueprint $table) {
                $table->dropConstrainedForeignId('group_id');
            });
        }

        if (Schema::hasTable('bids') && Schema::hasColumn('bids', 'group_id')) {
            Schema::table('bids', function (Blueprint $table) {
                $table->dropConstrainedForeignId('group_id');
            });
        }
    }
};