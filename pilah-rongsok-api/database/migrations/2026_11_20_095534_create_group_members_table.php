<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')
                ->constrained('groups')
                ->cascadeOnDelete();
            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->string('member_role', 20)->default('member'); // Hanya 2 role: 'leader' atau 'member'
            $table->timestamp('joined_at')->useCurrent();
            $table->timestamps();

            // Cegah duplikasi anggota warga pada kelompok yang sama
            $table->unique(['group_id', 'user_id']);
            $table->index(['user_id', 'member_role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_members');
    }
};