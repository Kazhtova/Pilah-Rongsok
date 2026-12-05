<?php

namespace Tests\Feature;

use App\Enums\AdminRole;
use App\Enums\KycStatus;
use App\Enums\UserRole;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthAndRbacSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(array $overrides = []): User
    {
        return User::create(array_merge([
            'name'        => 'Budi Warga',
            'email'       => 'budi_' . uniqid() . '@warga.com',
            'phone'       => '0812' . rand(10000000, 99999999),
            'role'        => UserRole::WARGA,
            'kyc_status'  => null,
            'is_verified' => false,
        ], $overrides));
    }

    private function createAdmin(array $overrides = []): Admin
    {
        return Admin::create(array_merge([
            'name'       => 'Admin Test',
            'email'      => 'admin_' . uniqid() . '@pilahrongsok.com',
            'password'   => 'password123',
            'admin_role' => AdminRole::OPERATOR,
            'is_active'  => true,
        ], $overrides));
    }

    /**
     * Skenario 1: Token User (Warga/Mitra/Kelompok) wajib ditolak (401) pada seluruh rute /api/admin/*
     */
    public function test_user_token_is_rejected_with_401_on_admin_endpoints(): void
    {
        $warga = $this->createUser(['is_verified' => true]);
        $targetUser = $this->createUser();

        // Autentikasi menggunakan guard default (users)
        Sanctum::actingAs($warga, ['*']);

        $this->getJson('/api/admin/auth/me')->assertStatus(401);
        $this->getJson('/api/admin/users')->assertStatus(401);
        $this->getJson("/api/admin/users/{$targetUser->id}")->assertStatus(401);
        $this->postJson("/api/admin/users/{$targetUser->id}/verify", ['action' => 'approve'])->assertStatus(401);
        $this->postJson('/api/admin/topup', ['user_id' => $targetUser->id, 'amount' => 50000])->assertStatus(401);
        $this->getJson('/api/admin/audit-logs')->assertStatus(401);
        $this->getJson('/api/admin/admins')->assertStatus(401);
    }

    /**
     * Skenario 2: Token Operator ditolak (403) pada endpoint khusus super_admin, namun diizinkan pada endpoint operasional
     */
    public function test_operator_cannot_access_super_admin_endpoints_but_can_verify_users(): void
    {
        $operator = $this->createAdmin(['admin_role' => AdminRole::OPERATOR]);
        $targetWarga = $this->createUser(['role' => UserRole::WARGA, 'is_verified' => false]);

        // Autentikasi khusus guard 'admin'
        Sanctum::actingAs($operator, ['*'], 'admin');

        // 1. Ditolak (403) pada rute khusus super_admin
        $this->postJson('/api/admin/topup', [
            'user_id' => $targetWarga->id,
            'amount'  => 50000,
        ])->assertStatus(403);

        $this->getJson('/api/admin/audit-logs')->assertStatus(403);
        $this->getJson('/api/admin/admins')->assertStatus(403);
        $this->postJson('/api/admin/admins', [
            'name'       => 'Operator Baru',
            'email'      => 'newop@pilahrongsok.com',
            'password'   => 'password123',
            'admin_role' => 'operator',
        ])->assertStatus(403);

        // 2. Diizinkan (200) pada operasional harian seperti melihat daftar & menyetujui user
        $this->getJson('/api/admin/users')->assertStatus(200);

        $this->postJson("/api/admin/users/{$targetWarga->id}/verify", [
            'action' => 'approve',
        ])->assertStatus(200);

        $this->assertTrue($targetWarga->fresh()->is_verified);

        // Pastikan jejak audit tercatat di database
        $this->assertDatabaseHas('admin_audit_logs', [
            'admin_id'     => $operator->id,
            'action'       => 'user.verify_approve',
            'subject_type' => User::class,
            'subject_id'   => $targetWarga->id,
        ]);
    }

    /**
     * Skenario 3: Super Admin memiliki akses penuh ke topup, audit-logs, dan manajemen operator
     */
    public function test_super_admin_can_access_restricted_endpoints_and_deactivate_operator(): void
    {
        $superAdmin = $this->createAdmin(['admin_role' => AdminRole::SUPER_ADMIN]);
        $operator   = $this->createAdmin(['admin_role' => AdminRole::OPERATOR, 'is_active' => true]);
        $targetUser = $this->createUser(['is_verified' => true]);

        Sanctum::actingAs($superAdmin, ['*'], 'admin');

        // Akses audit logs & topup berhasil
        $this->getJson('/api/admin/audit-logs')->assertStatus(200);
        $this->postJson('/api/admin/topup', [
            'user_id' => $targetUser->id,
            'amount'  => 25000,
        ])->assertStatus(200);

        // Menonaktifkan operator
        $this->patchJson("/api/admin/admins/{$operator->id}/status", [
            'is_active' => false,
        ])->assertStatus(200);

        $this->assertFalse($operator->fresh()->is_active);
    }

    /**
     * Skenario 4: Pengguna yang belum is_verified ditolak (403) pada skema orders & auctions, namun bisa akses riwayat
     */
    public function test_unverified_users_are_blocked_from_orders_and_auctions_with_403(): void
    {
        // Kasus A: Warga belum diverifikasi Admin
        $unverifiedWarga = $this->createUser([
            'role'        => UserRole::WARGA,
            'is_verified' => false,
        ]);

        Sanctum::actingAs($unverifiedWarga, ['*']);

        // Fitur baca/riwayat tetap boleh diakses (200)
        $this->getJson('/api/wallet/balance')->assertStatus(200);
        $this->getJson('/api/orders/history')->assertStatus(200);
        $this->getJson('/api/auctions/history')->assertStatus(200);

        // Skema utama orders & auctions wajib ditolak (403)
        $this->postJson('/api/orders', [])->assertStatus(403);
        $this->getJson('/api/orders/available')->assertStatus(403);
        $this->postJson('/api/auctions', [])->assertStatus(403);
        $this->getJson('/api/auctions/available')->assertStatus(403);

        // Kasus B: Mitra sudah ada dokumen KYC tapi kyc_status masih unverified
        $unverifiedMitra = $this->createUser([
            'role'             => UserRole::MITRA,
            'kyc_document_url' => '/storage/kyc-documents/ktp_dummy.jpg',
            'kyc_status'       => KycStatus::UNVERIFIED,
            'is_verified'      => false,
        ]);

        Sanctum::actingAs($unverifiedMitra, ['*']);

        $this->getJson('/api/orders/available')->assertStatus(403);
        $this->postJson('/api/auctions/1/bid', [])->assertStatus(403);
    }

    /**
     * Skenario 5: Siklus Penolakan KYC -> Upload Ulang (reupload-kyc) -> Persetujuan Ulang
     */
    public function test_mitra_can_reupload_kyc_after_rejection(): void
        {
            $defaultDisk = (string) config('filesystems.default', 'public');
            Storage::fake($defaultDisk);
    
            $oldFile = UploadedFile::fake()->image('ktp_buram.jpg');
            $oldPath = $oldFile->store('kyc-documents', $defaultDisk);
    
            $mitra = $this->createUser([
                'role'             => UserRole::MITRA,
                'kyc_document_url' => Storage::disk($defaultDisk)->url($oldPath),
                'kyc_status'       => KycStatus::REJECTED,
                'is_verified'      => false,
            ]);
    
            Sanctum::actingAs($mitra, ['*']);
    
            // Masih ditolak di skema utama sebelum upload ulang
            $this->getJson('/api/orders/available')->assertStatus(403);
    
            // Upload dokumen baru
            $newFile = UploadedFile::fake()->image('ktp_jelas.jpg');
            $response = $this->postJson('/api/auth/reupload-kyc', [
                'kyc_document' => $newFile,
            ]);
    
            $response->assertStatus(200);
    
            $mitra->refresh();
            $this->assertEquals(KycStatus::UNVERIFIED, $mitra->kyc_status);
            $this->assertFalse($mitra->is_verified);
            Storage::disk($defaultDisk)->assertMissing($oldPath);
        }
}