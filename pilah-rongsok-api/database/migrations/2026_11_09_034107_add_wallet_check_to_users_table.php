<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up()
    {
        DB::statement('ALTER TABLE users ADD CONSTRAINT check_wallet_balance_positive CHECK (wallet_balance >= 0)');
    }
    
    public function down()
    {
        DB::statement('ALTER TABLE users DROP CONSTRAINT check_wallet_balance_positive');
    }
};
