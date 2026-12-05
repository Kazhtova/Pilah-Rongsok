<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Konversi akun lama ber-role 'kelompok' menjadi 'warga' agar tidak melanggar constraint baru
        DB::table('users')
            ->where('role', 'kelompok')
            ->update([
                'role'       => 'warga',
                'kyc_status' => null,
            ]);

        // 2. Perbarui CHECK constraint pada kolom role di PostgreSQL (jika ada)
        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role::text = ANY (ARRAY['warga'::character varying, 'mitra'::character varying]::text[]))");

        // 3. Hapus kolom institution_name dari tabel users karena sudah dipindahkan ke tabel groups
        if (Schema::hasColumn('users', 'institution_name')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('institution_name');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'institution_name')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('institution_name')->nullable()->after('name');
            });
        }

        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role::text = ANY (ARRAY['warga'::character varying, 'mitra'::character varying, 'kelompok'::character varying]::text[]))");
    }
};