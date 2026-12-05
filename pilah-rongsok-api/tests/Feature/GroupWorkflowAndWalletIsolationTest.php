<?php

namespace Tests\Feature;

use App\Enums\KycStatus;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GroupWorkflowAndWalletIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function mockRedisAntiSniping(): void
    {
        // Cegah kegagalan 400 pada anti-sniping lelang jika Redis daemon tidak berjalan di lingkungan test
        Redis::shouldReceive('get')->andReturn(0);
        Redis::shouldReceive('incr')->andReturn(1);
        Redis::shouldReceive('expire')->andReturn(true);
    }

    private function createUser(array $overrides = [], float $walletBalance = 0): User
    {
        $user = User::create(array_merge([
            'name'        => 'Warga Test ' . uniqid(),
            'email'       => 'warga_' . uniqid() . '@pilahrongsok.com',
            'phone'       => '0812' . rand(10000000, 99999999),
            'role'        => UserRole::WARGA,
            'kyc_status'  => KycStatus::APPROVED,
            'is_verified' => true,
        ], $overrides));

        if ($walletBalance > 0) {
            $this->setWalletBalance($user, $walletBalance);
        }

        return $user->fresh();
    }

    private function setWalletBalance(User $user, float $amount): void
    {
        $user->forceFill(['wallet_balance' => number_format($amount, 2, '.', '')])->save();
    }

    private function createCategory(array $overrides = []): Category
    {
        return Category::create(array_merge([
            'name'         => 'Kardus Bekas ' . uniqid(),
            'price_per_kg' => 3000,
            'unit'         => 'kg',
            'is_active'    => true,
        ], $overrides));
    }

    private function createVerifiedGroupWithMembers(User $leader, User $member, float $initialBalance = 0): Group
    {
        $group = Group::create([
            'name'             => 'Karang Taruna RW 05',
            'institution_type' => 'karang_taruna',
            'leader_id'        => $leader->id,
            'address_notes'    => 'Balai RW 05 Sukolilo, Surabaya',
            'kyc_document_url' => '/storage/group-documents/sk_dummy.jpg',
            'kyc_status'       => KycStatus::APPROVED,
            'is_verified'      => true,
            'wallet_balance'   => $initialBalance,
        ]);

        GroupMember::create([
            'group_id'    => $group->id,
            'user_id'     => $leader->id,
            'member_role' => 'leader',
            'joined_at'   => now(),
        ]);

        GroupMember::create([
            'group_id'    => $group->id,
            'user_id'     => $member->id,
            'member_role' => 'member',
            'joined_at'   => now(),
        ]);

        return $group;
    }

    private function assertBidSucceeded(TestResponse $response): void
    {
        if ($response->status() !== 200) {
            $this->fail(
                "Expected bid status 200 but received {$response->status()}:\n" .
                json_encode($response->json(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
            );
        }
    }

    /**
     * Skenario 1: Pembentukan Kelompok, Hak Akses Leader vs Member, & Blokir Top-Up/Transaksi Sebelum ACC Admin
     */
    public function test_group_creation_member_rbac_and_unverified_transaction_block(): void
    {
        Storage::fake('public');

        $leader   = $this->createUser(['name' => 'Warga A Leader']);
        $member   = $this->createUser(['name' => 'Warga B Member']);
        $outsider = $this->createUser(['name' => 'Warga Luar']);
        $category = $this->createCategory();

        // 1. Leader membuat kelompok (status awal pending & belum is_verified)
        Sanctum::actingAs($leader, ['*']);

        $createRes = $this->post('/api/groups', [
            'name'             => 'Bank Sampah Melati',
            'institution_type' => 'bank_sampah',
            'address_notes'    => 'Jl. Keputih Tegal, Surabaya',
            'latitude'         => -7.2820,
            'longitude'        => 112.7944,
            'kyc_document'     => UploadedFile::fake()->image('sk_kelompok.jpg'),
        ], ['Accept' => 'application/json']);

        $createRes->assertStatus(201);
        $groupId = $createRes->json('data.id');

        // 2. Leader menambahkan Member
        $this->postJson("/api/groups/{$groupId}/members", [
            'identifier' => $member->phone,
        ])->assertStatus(201);

        // 3. Member biasa ditolak (403) saat mencoba menambah anggota lain
        Sanctum::actingAs($member, ['*']);
        $this->postJson("/api/groups/{$groupId}/members", [
            'identifier' => $outsider->phone,
        ])->assertStatus(403);

        // 4. Sebelum di-ACC Admin, top-up maupun pembuatan pesanan/lelang atas nama kelompok wajib ditolak (403)
        $this->postJson('/api/wallet/topup', [
            'amount'         => 100000,
            'payment_method' => 'SP',
            'group_id'       => $groupId,
        ])->assertStatus(403);

        $this->postJson('/api/orders', [
            'order_type'       => 'hibah',
            'category_id'      => $category->id,
            'estimated_weight' => 5,
            'photo_url'        => 'https://example.com/foto.jpg',
            'latitude'         => -7.2820,
            'longitude'        => 112.7944,
            'group_id'         => $groupId,
        ])->assertStatus(403);

        $this->postJson('/api/auctions', [
            'category_id'      => $category->id,
            'estimated_weight' => 10,
            'photo_url'        => 'https://example.com/lelang.jpg',
            'latitude'         => -7.2820,
            'longitude'        => 112.7944,
            'base_price'       => 20000,
            'duration_hours'   => 3,
            'group_id'         => $groupId,
        ])->assertStatus(403);

        // 5. Warga luar yang bukan anggota ditolak (403) saat mengakses detail kelompok
        Sanctum::actingAs($outsider, ['*']);
        $this->getJson("/api/groups/{$groupId}")->assertStatus(403);
    }

    /**
     * Skenario 2: Isolasi Dompet Kelompok — Top-Up Kelompok Hanya Masuk ke groups.wallet_balance
     */
    public function test_group_wallet_topup_is_strictly_isolated_from_member_personal_wallet(): void
    {
        $leader = $this->createUser([], 15000);
        $member = $this->createUser([], 25000);
        $group  = $this->createVerifiedGroupWithMembers($leader, $member, 0);

        // Simulasi kredit top-up atas nama kelompok oleh member
        app(WalletService::class)->topup($member, 100000, 'Topup Dompet Kelompok', $group);

        $this->assertEquals('100000.00', $group->fresh()->wallet_balance);
        $this->assertEquals('15000.00', $leader->fresh()->wallet_balance);
        $this->assertEquals('25000.00', $member->fresh()->wallet_balance);

        // Cek endpoint saldo kelompok vs saldo pribadi member
        Sanctum::actingAs($member, ['*']);

        $this->getJson("/api/wallet/balance?group_id={$group->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.saldo_tersedia', '100000.00');

        $this->getJson('/api/wallet/balance')
            ->assertStatus(200)
            ->assertJsonPath('data.saldo_tersedia', '25000.00');
    }

    /**
     * Skenario 3: Jual Beli Atas Nama Kelompok (Escrow Hold & Refund Sisa dari Dompet Kelompok)
     */
    public function test_group_accepts_and_settles_jual_beli_using_only_group_wallet(): void
    {
        $leader   = $this->createUser([], 0);
        $member   = $this->createUser([], 0);
        $seller   = $this->createUser([], 0);
        $group    = $this->createVerifiedGroupWithMembers($leader, $member, 100000);
        $category = $this->createCategory(['price_per_kg' => 3000]);

        // 1. Warga Penjual membuat pesanan jual_beli (10 kg x Rp 3.000 = Rp 30.000)
        Sanctum::actingAs($seller, ['*']);
        $orderRes = $this->postJson('/api/orders', [
            'order_type'       => 'jual_beli',
            'category_id'      => $category->id,
            'estimated_weight' => 10,
            'photo_url'        => 'https://example.com/kardus.jpg',
            'latitude'         => -7.2825,
            'longitude'        => 112.7948,
        ])->assertStatus(201);

        $orderId = $orderRes->json('data.id');

        // 2. Member mengambil pesanan atas nama kelompok -> Escrow 120% (Rp 36.000) ditahan dari saldo kelompok
        Sanctum::actingAs($member, ['*']);
        $this->postJson("/api/orders/{$orderId}/accept", [
            'group_id' => $group->id,
        ])->assertStatus(200);

        $this->assertEquals('64000.00', $group->fresh()->wallet_balance);
        $this->assertEquals('0.00', $member->fresh()->wallet_balance);

        // 3. Leader menginput berat aktual (9.5 kg -> Rp 28.500)
        Sanctum::actingAs($leader, ['*']);
        $this->postJson("/api/orders/{$orderId}/weigh", [
            'actual_weight'      => 9.5,
            'weighing_photo_url' => 'https://example.com/timbang.jpg',
        ])->assertStatus(200);

        // 4. Penjual menyetujui -> Rp 28.500 cair ke Penjual, sisa escrow Rp 7.500 kembali ke dompet kelompok
        Sanctum::actingAs($seller, ['*']);
        $this->postJson("/api/orders/{$orderId}/approve")->assertStatus(200);

        $this->assertEquals('28500.00', $seller->fresh()->wallet_balance);
        $this->assertEquals('71500.00', $group->fresh()->wallet_balance);
        $this->assertEquals('0.00', $leader->fresh()->wallet_balance);
        $this->assertEquals('0.00', $member->fresh()->wallet_balance);
    }

    /**
     * Skenario 4: Kelompok Membuka Lelang & Dana Hasil Lelang Masuk ke Saldo Kelompok (Bukan Saldo Anggota)
     */
    public function test_auction_created_by_group_credits_proceeds_to_group_wallet(): void
    {
        $this->mockRedisAntiSniping();

        $leader   = $this->createUser([], 0);
        $member   = $this->createUser([], 0);
        $group    = $this->createVerifiedGroupWithMembers($leader, $member, 0);
        $mitra    = $this->createUser([
            'role'             => UserRole::MITRA,
            'kyc_document_url' => '/storage/kyc-documents/ktp_mitra.jpg',
            'kyc_status'       => KycStatus::APPROVED,
            'is_verified'      => true,
        ], 100000);
        $category = $this->createCategory(['price_per_kg' => 5000]);

        // 1. Leader membuka lelang atas nama kelompok
        Sanctum::actingAs($leader, ['*']);
        $auctionRes = $this->postJson('/api/auctions', [
            'category_id'      => $category->id,
            'estimated_weight' => 20,
            'photo_url'        => 'https://example.com/besi.jpg',
            'latitude'         => -7.2820,
            'longitude'        => 112.7944,
            'base_price'       => 50000,
            'duration_hours'   => 3,
            'group_id'         => $group->id,
        ])->assertStatus(201);

        $auctionId = $auctionRes->json('data.id');

        // 2. Uji anti self-dealing: Member kelompok sendiri dilarang menawar lelang kelompoknya (403)
        Sanctum::actingAs($member, ['*']);
        $this->postJson("/api/auctions/{$auctionId}/bid", [
            'bid_amount' => 50000,
            'group_id'   => $group->id,
        ])->assertStatus(403);

        // 3. Mitra menawar Rp 55.000
        Sanctum::actingAs($mitra, ['*']);
        $bidRes = $this->postJson("/api/auctions/{$auctionId}/bid", [
            'bid_amount' => 55000,
        ]);
        $this->assertBidSucceeded($bidRes);

        $this->assertEquals('45000.00', $mitra->fresh()->wallet_balance);

        // 4. Member kelompok melakukan Early Close lelang -> Mitra ditetapkan pemenang
        Sanctum::actingAs($member, ['*']);
        $this->postJson("/api/auctions/{$auctionId}/close")->assertStatus(200);

        // 5. Mitra menginput berat aktual & Leader menyetujui settlement
        Sanctum::actingAs($mitra, ['*']);
        $this->postJson("/api/orders/{$auctionId}/weigh", [
            'actual_weight'      => 19.5,
            'weighing_photo_url' => 'https://example.com/timbang_lelang.jpg',
        ])->assertStatus(200);

        Sanctum::actingAs($leader, ['*']);
        $this->postJson("/api/orders/{$auctionId}/approve")->assertStatus(200);

        // 6. Pastikan Rp 55.000 masuk ke groups.wallet_balance, saldo leader & member tetap 0
        $this->assertEquals('55000.00', $group->fresh()->wallet_balance);
        $this->assertEquals('0.00', $leader->fresh()->wallet_balance);
        $this->assertEquals('0.00', $member->fresh()->wallet_balance);
    }

    /**
     * Skenario 5: Outbid Refund Lelang & Pembatalan Pesanan Mengembalikan 100% ke Dompet Kelompok
     */
    public function test_group_outbid_refund_and_order_cancellation_return_100_percent_to_group_wallet(): void
    {
        $this->mockRedisAntiSniping();

        $leader   = $this->createUser([], 0);
        $member   = $this->createUser([], 0);
        $seller   = $this->createUser([], 0);
        $group    = $this->createVerifiedGroupWithMembers($leader, $member, 100000);
        $mitra    = $this->createUser([
            'role'             => UserRole::MITRA,
            'kyc_document_url' => '/storage/kyc-documents/ktp_mitra2.jpg',
            'kyc_status'       => KycStatus::APPROVED,
            'is_verified'      => true,
        ], 100000);
        $category = $this->createCategory(['price_per_kg' => 2000]);

        // --- Bagian A: Uji Outbid Refund ke Dompet Kelompok ---
        Sanctum::actingAs($seller, ['*']);
        $auctionRes = $this->postJson('/api/auctions', [
            'category_id'      => $category->id,
            'estimated_weight' => 25,
            'photo_url'        => 'https://example.com/tembaga.jpg',
            'latitude'         => -7.2825,
            'longitude'        => 112.7948,
            'base_price'       => 40000,
            'duration_hours'   => 3,
        ])->assertStatus(201);

        $auctionId = $auctionRes->json('data.id');

        // Kelompok menawar Rp 40.000 -> Saldo kelompok jadi Rp 60.000
        Sanctum::actingAs($member, ['*']);
        $groupBidRes = $this->postJson("/api/auctions/{$auctionId}/bid", [
            'bid_amount' => 40000,
            'group_id'   => $group->id,
        ]);
        $this->assertBidSucceeded($groupBidRes);

        $this->assertEquals('60000.00', $group->fresh()->wallet_balance);

        // Mitra meng-outbid Rp 45.000 -> Rp 40.000 wajib kembali 100% ke saldo kelompok
        Sanctum::actingAs($mitra, ['*']);
        $bidRes = $this->postJson("/api/auctions/{$auctionId}/bid", [
            'bid_amount' => 45000,
        ]);
        $this->assertBidSucceeded($bidRes);

        $this->assertEquals('100000.00', $group->fresh()->wallet_balance);
        $this->assertEquals('0.00', $member->fresh()->wallet_balance);

        // --- Bagian B: Uji Pembatalan Jual Beli oleh Kelompok -> Refund 100% ke Dompet Kelompok ---
        Sanctum::actingAs($seller, ['*']);
        $orderRes = $this->postJson('/api/orders', [
            'order_type'       => 'jual_beli',
            'category_id'      => $category->id,
            'estimated_weight' => 10,
            'photo_url'        => 'https://example.com/plastik.jpg',
            'latitude'         => -7.2825,
            'longitude'        => 112.7948,
        ])->assertStatus(201);

        $orderId = $orderRes->json('data.id');

        // Leader mengambil order atas nama kelompok (hold 120% x 20.000 = 24.000 -> sisa 76.000)
        Sanctum::actingAs($leader, ['*']);
        $this->postJson("/api/orders/{$orderId}/accept", [
            'group_id' => $group->id,
        ])->assertStatus(200);

        $this->assertEquals('76000.00', $group->fresh()->wallet_balance);

        // Member membatalkan pesanan dengan bukti -> Rp 24.000 kembali penuh ke saldo kelompok
        Sanctum::actingAs($member, ['*']);
        $this->postJson("/api/orders/{$orderId}/cancel", [
            'cancel_reason_code' => 'goods_not_matching',
            'cancel_reason'      => 'Barang sudah diangkut pihak lain.',
            'cancel_proof_url'   => 'https://example.com/bukti_batal.jpg',
        ])->assertStatus(200);

        $this->assertEquals('100000.00', $group->fresh()->wallet_balance);
        $this->assertEquals('0.00', $leader->fresh()->wallet_balance);
        $this->assertEquals('0.00', $member->fresh()->wallet_balance);
    }

    /**
     * Skenario 6: Skema Hibah Atas Nama Kelompok (Zero Escrow — Saldo Tidak Berubah)
     */
    public function test_group_hibah_workflow_uses_zero_escrow(): void
    {
        $leader   = $this->createUser([], 0);
        $member   = $this->createUser([], 0);
        $taker    = $this->createUser([], 0);
        $group    = $this->createVerifiedGroupWithMembers($leader, $member, 50000);
        $category = $this->createCategory(['price_per_kg' => 2500]);

        // 1. Member membuat pesanan hibah atas nama kelompok
        Sanctum::actingAs($member, ['*']);
        $hibahRes = $this->postJson('/api/orders', [
            'order_type'       => 'hibah',
            'category_id'      => $category->id,
            'estimated_weight' => 5,
            'photo_url'        => 'https://example.com/hibah.jpg',
            'latitude'         => -7.2820,
            'longitude'        => 112.7944,
            'group_id'         => $group->id,
        ])->assertStatus(201);

        $hibahId = $hibahRes->json('data.id');

        // 2. Warga sekitar mengambil hibah dalam radius 2 km
        Sanctum::actingAs($taker, ['*']);
        $this->postJson("/api/orders/{$hibahId}/accept", [
            'latitude'  => -7.2821,
            'longitude' => 112.7945,
        ])->assertStatus(200);

        // 3. Input berat & approve oleh leader kelompok
        $this->postJson("/api/orders/{$hibahId}/weigh", [
            'actual_weight'      => 5.2,
            'weighing_photo_url' => 'https://example.com/timbang_hibah.jpg',
        ])->assertStatus(200);

        Sanctum::actingAs($leader, ['*']);
        $this->postJson("/api/orders/{$hibahId}/approve")->assertStatus(200);

        // Saldo kelompok dan seluruh user tetap tidak berubah
        $this->assertEquals('50000.00', $group->fresh()->wallet_balance);
        $this->assertEquals('0.00', $leader->fresh()->wallet_balance);
        $this->assertEquals('0.00', $member->fresh()->wallet_balance);
        $this->assertEquals('0.00', $taker->fresh()->wallet_balance);
    }

    /**
     * Skenario 7: Pembatalan oleh Pembuat Setelah Escrow Kelompok Terkunci -> Refund 100% ke Dompet Kelompok
     */
    /**
         * Skenario 7: Pembatalan oleh Pembuat Setelah Escrow Kelompok Terkunci -> Refund 100% ke Dompet Kelompok
         */
        public function test_creator_cancellation_after_group_escrow_lock_refunds_group_wallet(): void
        {
            $leader   = $this->createUser([], 0);
            $member   = $this->createUser([], 0);
            $seller   = $this->createUser([], 0);
            $group    = $this->createVerifiedGroupWithMembers($leader, $member, 100000);
            $category = $this->createCategory(['price_per_kg' => 3000]);
    
            // 1. Seller membuat order jual_beli (10 kg x Rp 3.000 = Rp 30.000)
            Sanctum::actingAs($seller, ['*']);
            $orderId = $this->postJson('/api/orders', [
                'order_type'       => 'jual_beli',
                'category_id'      => $category->id,
                'estimated_weight' => 10,
                'photo_url'        => 'https://example.com/kardus2.jpg',
                'latitude'         => -7.2825,
                'longitude'        => 112.7948,
            ])->assertStatus(201)->json('data.id');
    
            // 2. Member mengambil order atas nama kelompok -> hold 120% (Rp 36.000) -> saldo kelompok Rp 64.000
            Sanctum::actingAs($member, ['*']);
            $this->postJson("/api/orders/{$orderId}/accept", [
                'group_id' => $group->id,
            ])->assertStatus(200);
    
            $this->assertEquals('64000.00', $group->fresh()->wallet_balance);
    
            // 3. Seller (pembuat order) membatalkan order -> Rp 36.000 kembali ke dompet kelompok
            Sanctum::actingAs($seller, ['*']);
            $this->postJson("/api/orders/{$orderId}/cancel-creator", [
                'cancel_reason_code' => 'seller_changed_mind',
                'cancel_reason'      => 'Dibatalkan oleh penjual.',
            ])->assertStatus(200);
    
            $this->assertEquals('100000.00', $group->fresh()->wallet_balance);
            $this->assertEquals('0.00', $leader->fresh()->wallet_balance);
            $this->assertEquals('0.00', $member->fresh()->wallet_balance);
        }
    
        /**
         * Skenario 8: Keberatan (Objection) pada Order yang Diambil Kelompok -> Refund 100% ke Dompet Kelompok
         */
        public function test_objection_on_group_taken_order_refunds_full_escrow_to_group_wallet(): void
        {
            $leader   = $this->createUser([], 0);
            $member   = $this->createUser([], 0);
            $seller   = $this->createUser([], 0);
            $group    = $this->createVerifiedGroupWithMembers($leader, $member, 100000);
            $category = $this->createCategory(['price_per_kg' => 3000]);
    
            // 1. Seller membuat order jual_beli (10 kg x Rp 3.000 = Rp 30.000)
            Sanctum::actingAs($seller, ['*']);
            $orderId = $this->postJson('/api/orders', [
                'order_type'       => 'jual_beli',
                'category_id'      => $category->id,
                'estimated_weight' => 10,
                'photo_url'        => 'https://example.com/kardus3.jpg',
                'latitude'         => -7.2825,
                'longitude'        => 112.7948,
            ])->assertStatus(201)->json('data.id');
    
            // 2. Member mengambil order atas nama kelompok -> hold 120% (Rp 36.000)
            Sanctum::actingAs($member, ['*']);
            $this->postJson("/api/orders/{$orderId}/accept", [
                'group_id' => $group->id,
            ])->assertStatus(200);
    
            // 3. Leader menginput berat aktual
            Sanctum::actingAs($leader, ['*']);
            $this->postJson("/api/orders/{$orderId}/weigh", [
                'actual_weight'      => 10,
                'weighing_photo_url' => 'https://example.com/timbang3.jpg',
            ])->assertStatus(200);
    
            // 4. Seller mengajukan keberatan -> Rp 36.000 kembali 100% ke dompet kelompok
            Sanctum::actingAs($seller, ['*']);
            $this->postJson("/api/orders/{$orderId}/objection", [
                'cancel_reason_code' => 'seller_objection_weight',
                'cancel_reason'      => 'Timbangan tidak sesuai kesepakatan.',
            ])->assertStatus(200);
    
            $this->assertEquals('100000.00', $group->fresh()->wallet_balance);
            $this->assertEquals('0.00', $leader->fresh()->wallet_balance);
            $this->assertEquals('0.00', $member->fresh()->wallet_balance);
        }

    /**
     * Skenario 9: Anggota Tidak Bisa Keluar atau Dikeluarkan (422) Saat Masih Ada Transaksi Aktif Kelompok
     */
    public function test_member_cannot_leave_or_be_removed_during_active_group_transaction(): void
    {
        $leader   = $this->createUser([], 0);
        $member   = $this->createUser([], 0);
        $seller   = $this->createUser([], 0);
        $group    = $this->createVerifiedGroupWithMembers($leader, $member, 100000);
        $category = $this->createCategory(['price_per_kg' => 3000]);

        Sanctum::actingAs($seller, ['*']);
        $orderId = $this->postJson('/api/orders', [
            'order_type'       => 'jual_beli',
            'category_id'      => $category->id,
            'estimated_weight' => 10,
            'photo_url'        => 'https://example.com/kardus4.jpg',
            'latitude'         => -7.2825,
            'longitude'        => 112.7948,
        ])->assertStatus(201)->json('data.id');

        // Member mengambil order atas nama kelompok -> order aktif melibatkan member di kelompok ini
        Sanctum::actingAs($member, ['*']);
        $this->postJson("/api/orders/{$orderId}/accept", [
            'group_id' => $group->id,
        ])->assertStatus(200);

        // Member mencoba keluar sendiri -> ditolak (422)
        $this->postJson("/api/groups/{$group->id}/leave")->assertStatus(422);

        // Leader mencoba mengeluarkan member -> ditolak (422)
        Sanctum::actingAs($leader, ['*']);
        $this->deleteJson("/api/groups/{$group->id}/members/{$member->id}")->assertStatus(422);
    }
}