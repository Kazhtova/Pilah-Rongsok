<?php

namespace Tests\Feature;

use App\Enums\KycStatus;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Jobs\CloseAuctionJob;
use App\Models\Category;
use App\Models\Order;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EndToEndBusinessFlowTest extends TestCase
{
    use RefreshDatabase;

    private function createVerifiedUser(UserRole $role, float $balance = 0): User
    {
        $isWarga = $role === UserRole::WARGA;

        $user = new User();
        $user->forceFill([
            'name'             => 'User ' . $role->value . ' ' . uniqid(),
            'email'            => uniqid() . '@pilahrongsok.com',
            'phone'            => '0812' . rand(10000000, 99999999),
            'role'             => $role,
            'kyc_document_url' => $isWarga ? null : '/storage/kyc-documents/verified_ktp.jpg',
            'kyc_status'       => $isWarga ? null : KycStatus::APPROVED,
            'is_verified'      => true,
        ]);
        $user->save();

        if ($balance > 0) {
            app(WalletService::class)->topup($user, $balance, 'Initial Test Balance');
        }

        return $user->fresh();
    }

    private function createCategory(float $pricePerKg = 5000): Category
    {
        return Category::create([
            'name'         => 'Kardus Bekas',
            'price_per_kg' => $pricePerKg,
        ]);
    }

    /**
     * E2E Skenario 1: Alur Order Jual Beli (Create -> Pool -> Accept -> Weigh -> Approve & Refund Selisih Escrow)
     */
    public function test_e2e_jual_beli_order_lifecycle_with_weight_adjustment(): void
    {
        $warga    = $this->createVerifiedUser(UserRole::WARGA, 0);
        $mitra    = $this->createVerifiedUser(UserRole::MITRA, 100000);
        $category = $this->createCategory(5000);

        // 1. Warga membuat order estimasi 10 kg (Estimasi Rp 50.000)
        Sanctum::actingAs($warga);
        $createRes = $this->postJson('/api/orders', [
            'order_type'       => 'jual_beli',
            'category_id'      => $category->id,
            'estimated_weight' => 10,
            'photo_url'        => '/storage/orders/rongsok.jpg',
            'latitude'         => -7.2575,
            'longitude'        => 112.7521,
            'address_notes'    => 'Depan Balai Kota',
        ])->assertStatus(201);

        $orderId = $createRes->json('data.id');

        // 2. Mitra melihat order di bursa dan mengambilnya (Escrow ditahan 120% x 50.000 = 60.000)
        Sanctum::actingAs($mitra);
        $this->getJson('/api/orders/available?latitude=-7.2575&longitude=112.7521')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.data');

        $this->postJson("/api/orders/{$orderId}/accept")->assertStatus(200);
        $this->assertEquals('40000.00', $mitra->fresh()->wallet_balance);

        // 3. Mitra menimbang aktual 8 kg (Total harga aktual = 8 x 5.000 = 40.000)
        $this->postJson("/api/orders/{$orderId}/weigh", [
            'actual_weight'      => 8,
            'weighing_photo_url' => '/storage/orders/timbangan.jpg',
        ])->assertStatus(200);

        // 4. Warga menyetujui & settle transaksi
        Sanctum::actingAs($warga);
        $this->postJson("/api/orders/{$orderId}/approve")->assertStatus(200);

        $order       = Order::find($orderId);
        $statusValue = $order->status instanceof \BackedEnum ? $order->status->value : $order->status;

        $this->assertEquals(OrderStatus::COMPLETED->value, $statusValue);
        $this->assertEquals('40000.00', $warga->fresh()->wallet_balance);
        $this->assertEquals('60000.00', $mitra->fresh()->wallet_balance);
    }

    /**
     * E2E Skenario 2: Alur Lelang Manual Close (Open -> Bid 1 -> Bid 2 & Outbid Refund -> Close -> Weigh -> Settle)
     */
    public function test_e2e_auction_lifecycle_with_outbid_refund_and_settlement(): void
    {
        $warga    = $this->createVerifiedUser(UserRole::WARGA, 0);
        $mitraA   = $this->createVerifiedUser(UserRole::MITRA, 100000);
        $mitraB   = $this->createVerifiedUser(UserRole::MITRA, 100000);
        $category = $this->createCategory(4000);

        Sanctum::actingAs($warga);
        $auctionRes = $this->postJson('/api/auctions', [
            'category_id'      => $category->id,
            'estimated_weight' => 15,
            'photo_url'        => '/storage/auctions/besi.jpg',
            'latitude'         => -7.2575,
            'longitude'        => 112.7521,
            'base_price'       => 50000,
            'duration_hours'   => 3,
        ])->assertStatus(201);

        $auctionId = $auctionRes->json('data.id');

        // Mitra A menawar 50.000 -> saldo Mitra A tertahan menjadi 50.000
        Sanctum::actingAs($mitraA);
        $this->postJson("/api/auctions/{$auctionId}/bid", ['bid_amount' => 50000])->assertStatus(200);
        $this->assertEquals('50000.00', $mitraA->fresh()->wallet_balance);

        // Mitra B menawar 60.000 -> Mitra A otomatis di-refund menjadi 100.000, Mitra B tertahan menjadi 40.000
        Sanctum::actingAs($mitraB);
        $this->postJson("/api/auctions/{$auctionId}/bid", ['bid_amount' => 60000])->assertStatus(200);
        $this->assertEquals('100000.00', $mitraA->fresh()->wallet_balance);
        $this->assertEquals('40000.00', $mitraB->fresh()->wallet_balance);

        // Majukan waktu 4 jam melewati batas lelang, lalu Warga menutup lelang
        $this->travel(4)->hours();

        Sanctum::actingAs($warga);
        $this->postJson("/api/auctions/{$auctionId}/close")
            ->assertStatus(200)
            ->assertJsonPath('data.taker_id', $mitraB->id)
            ->assertJsonPath('data.total_price', '60000.00');

        // Pemenang (Mitra B) input berat aktual, lalu Warga approve & settle
        Sanctum::actingAs($mitraB);
        $this->postJson("/api/orders/{$auctionId}/weigh", [
            'actual_weight'      => 14.5,
            'weighing_photo_url' => '/storage/auctions/timbangan_lelang.jpg',
        ])->assertStatus(200);

        Sanctum::actingAs($warga);
        $this->postJson("/api/orders/{$auctionId}/approve")->assertStatus(200);

        $this->assertEquals('60000.00', $warga->fresh()->wallet_balance);
        $this->assertEquals('40000.00', $mitraB->fresh()->wallet_balance);
    }

    /**
     * E2E Skenario 3: Keberatan Pembuat Order (Objection) -> Escrow Mitra Dikembalikan 100%
     */
    public function test_e2e_creator_objection_refunds_100_percent_escrow_to_taker(): void
    {
        $warga    = $this->createVerifiedUser(UserRole::WARGA, 0);
        $mitra    = $this->createVerifiedUser(UserRole::MITRA, 100000);
        $category = $this->createCategory(5000);

        Sanctum::actingAs($warga);
        $orderId = $this->postJson('/api/orders', [
            'order_type'       => 'jual_beli',
            'category_id'      => $category->id,
            'estimated_weight' => 10,
            'photo_url'        => '/storage/orders/rongsok.jpg',
            'latitude'         => -7.2575,
            'longitude'        => 112.7521,
        ])->json('data.id');

        Sanctum::actingAs($mitra);
        $this->postJson("/api/orders/{$orderId}/accept")->assertStatus(200);
        $this->assertEquals('40000.00', $mitra->fresh()->wallet_balance);

        $this->postJson("/api/orders/{$orderId}/weigh", [
            'actual_weight'      => 5,
            'weighing_photo_url' => '/storage/orders/timbangan.jpg',
        ])->assertStatus(200);

        Sanctum::actingAs($warga);
        $this->postJson("/api/orders/{$orderId}/objection", [
            'cancel_reason_code' => 'seller_objection_weight',
            'cancel_reason'      => 'Timbangan tidak sesuai kesepakatan',
        ])->assertStatus(200);

        $this->assertEquals('100000.00', $mitra->fresh()->wallet_balance);
        $this->assertEquals('0.00', $warga->fresh()->wallet_balance);
    }

    /**
     * E2E Skenario 4: Otomatisasi Penutupan Lelang 12 Jam via Delayed Job & Scheduler Command
     */
    public function test_e2e_automatic_auction_closure_after_12_hours(): void
    {
        Queue::fake();

        $warga    = $this->createVerifiedUser(UserRole::WARGA, 0);
        $mitra    = $this->createVerifiedUser(UserRole::MITRA, 150000);
        $category = $this->createCategory(4000);

        // 1. Warga membuka lelang durasi 12 jam
        Sanctum::actingAs($warga);
        $auctionRes = $this->postJson('/api/auctions', [
            'category_id'      => $category->id,
            'estimated_weight' => 20,
            'photo_url'        => '/storage/auctions/tembaga.jpg',
            'latitude'         => -7.2575,
            'longitude'        => 112.7521,
            'base_price'       => 80000,
            'duration_hours'   => 12,
        ])->assertStatus(201);

        $auctionId = $auctionRes->json('data.id');

        // Pastikan Delayed Job CloseAuctionJob terjadwal masuk ke queue
        Queue::assertPushed(CloseAuctionJob::class, function ($job) use ($auctionId) {
            return $job->orderId === $auctionId && $job->delay !== null;
        });

        // 2. Mitra menawar Rp 85.000
        Sanctum::actingAs($mitra);
        $this->postJson("/api/auctions/{$auctionId}/bid", ['bid_amount' => 85000])
            ->assertStatus(200);
        $this->assertEquals('65000.00', $mitra->fresh()->wallet_balance);

        // 3. Sebelum 12 jam (baru 11 jam), command scheduler tidak boleh menutup lelang
        $this->travel(11)->hours();
        $this->artisan('auctions:close-expired')->assertExitCode(0);

        $orderBefore  = Order::find($auctionId);
        $statusBefore = $orderBefore->status instanceof \BackedEnum ? $orderBefore->status->value : $orderBefore->status;
        $this->assertEquals(OrderStatus::BIDDING_ACTIVE->value, $statusBefore);
        $this->assertNull($orderBefore->taker_id);

        // 4. Tepat setelah melewati 12 jam (+1 jam lagi), scheduler otomatis menutup lelang & menetapkan pemenang
        $this->travel(1)->hours();
        $this->artisan('auctions:close-expired')->assertExitCode(0);

        $orderAfter  = Order::find($auctionId);
        $statusAfter = $orderAfter->status instanceof \BackedEnum ? $orderAfter->status->value : $orderAfter->status;
        $this->assertEquals(OrderStatus::ACCEPTED->value, $statusAfter);
        $this->assertEquals($mitra->id, $orderAfter->taker_id);
        $this->assertEquals('85000.00', $orderAfter->total_price);

        // 5. Pemenang menyelesaikan penimbangan & Warga approve -> saldo Rp 85.000 cair ke Warga
        Sanctum::actingAs($mitra);
        $this->postJson("/api/orders/{$auctionId}/weigh", [
            'actual_weight'      => 19.8,
            'weighing_photo_url' => '/storage/auctions/timbangan_auto.jpg',
        ])->assertStatus(200);

        Sanctum::actingAs($warga);
        $this->postJson("/api/orders/{$auctionId}/approve")->assertStatus(200);

        $this->assertEquals('85000.00', $warga->fresh()->wallet_balance);
        $this->assertEquals('65000.00', $mitra->fresh()->wallet_balance);
    }

    /**
     * E2E Skenario 5 (Poin 1): Edit & Hapus Order Jual-Beli dan Hibah (Boleh saat Pending, Terkunci 403 setelah Accepted)
     */
    public function test_e2e_jual_beli_and_hibah_can_be_edited_or_deleted_only_while_pending(): void
    {
        $warga   = $this->createVerifiedUser(UserRole::WARGA, 0);
        $mitra   = $this->createVerifiedUser(UserRole::MITRA, 200000);
        $catAwal = $this->createCategory(5000);
        $catBaru = Category::create(['name' => 'Besi Tua', 'price_per_kg' => 7000]);

        // 1. Warga membuat order HIBAH, memeriksa detail form edit (GET), mengedit, lalu menghapus saat masih pending
        Sanctum::actingAs($warga);
        $hibahRes = $this->postJson('/api/orders', [
            'order_type'       => 'hibah',
            'category_id'      => $catAwal->id,
            'estimated_weight' => 5,
            'photo_url'        => '/storage/orders/hibah_awal.jpg',
            'latitude'         => -7.2575,
            'longitude'        => 112.7521,
            'address_notes'    => 'Rumah Nomor 10',
        ])->assertStatus(201);

        $hibahId = $hibahRes->json('data.id');

        $this->getJson("/api/orders/{$hibahId}")
            ->assertStatus(200)
            ->assertJsonPath('meta.can_edit', true)
            ->assertJsonPath('meta.can_delete', true);

        $this->putJson("/api/orders/{$hibahId}", [
            'estimated_weight' => 8,
            'address_notes'    => 'Pagar Hitam Nomor 10',
        ])->assertStatus(200)
          ->assertJsonPath('data.estimated_weight', '8.00')
          ->assertJsonPath('data.price_per_kg_snapshot', '0.00');

        $this->deleteJson("/api/orders/{$hibahId}")
            ->assertStatus(200);

        $this->assertSoftDeleted('orders', ['id' => $hibahId]);

        // 2. Warga membuat order JUAL BELI dan mengedit berat & kategori saat masih pending
        $jbRes = $this->postJson('/api/orders', [
            'order_type'       => 'jual_beli',
            'category_id'      => $catAwal->id,
            'estimated_weight' => 10,
            'photo_url'        => '/storage/orders/jb_awal.jpg',
            'latitude'         => -7.2575,
            'longitude'        => 112.7521,
        ])->assertStatus(201);

        $jbId = $jbRes->json('data.id');

        $this->putJson("/api/orders/{$jbId}", [
            'category_id'      => $catBaru->id,
            'estimated_weight' => 12,
        ])->assertStatus(200)
          ->assertJsonPath('data.category_id', $catBaru->id)
          ->assertJsonPath('data.price_per_kg_snapshot', '7000.00')
          ->assertJsonPath('data.estimated_weight', '12.00');

        // 3. Mitra mengambil order (status berubah menjadi accepted)
        Sanctum::actingAs($mitra);
        $this->postJson("/api/orders/{$jbId}/accept")->assertStatus(200);

        // 4. Warga mencoba mengedit dan menghapus order yang sudah accepted -> Wajib ditolak 403 Forbidden
        Sanctum::actingAs($warga);
        $this->getJson("/api/orders/{$jbId}")
            ->assertStatus(200)
            ->assertJsonPath('meta.can_edit', false)
            ->assertJsonPath('meta.can_delete', false);

        $this->putJson("/api/orders/{$jbId}", [
            'estimated_weight' => 2,
        ])->assertStatus(403);

        $this->deleteJson("/api/orders/{$jbId}")
            ->assertStatus(403);

        $this->assertDatabaseHas('orders', ['id' => $jbId, 'deleted_at' => null]);
    }

    /**
     * E2E Skenario 6 (Poin 2): Validasi Dropdown Durasi Lelang (3, 6, 9, 12) & Early Close oleh Pembuat
     */
    public function test_e2e_auction_duration_dropdown_and_early_winner_selection(): void
    {
        $warga    = $this->createVerifiedUser(UserRole::WARGA, 0);
        $mitraA   = $this->createVerifiedUser(UserRole::MITRA, 150000);
        $mitraB   = $this->createVerifiedUser(UserRole::MITRA, 150000);
        $category = $this->createCategory(4000);

        Sanctum::actingAs($warga);

        // 1. Durasi di luar pilihan dropdown [3, 6, 9, 12] wajib ditolak 422
        $this->postJson('/api/auctions', [
            'category_id'      => $category->id,
            'estimated_weight' => 15,
            'photo_url'        => '/storage/auctions/besi.jpg',
            'latitude'         => -7.2575,
            'longitude'        => 112.7521,
            'base_price'       => 50000,
            'duration_hours'   => 5,
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['duration_hours']);

        // 2. Buat lelang valid dengan pilihan dropdown 9 jam
        $auctionRes = $this->postJson('/api/auctions', [
            'category_id'      => $category->id,
            'estimated_weight' => 15,
            'photo_url'        => '/storage/auctions/besi.jpg',
            'latitude'         => -7.2575,
            'longitude'        => 112.7521,
            'base_price'       => 50000,
            'duration_hours'   => 9,
        ])->assertStatus(201);

        $auctionId = $auctionRes->json('data.id');

        // 3. Pembuat mencoba Early Close saat belum ada penawar -> Wajib ditolak 400
        $this->postJson("/api/auctions/{$auctionId}/close")
            ->assertStatus(400);

        // 4. Mitra A menawar 55.000, lalu Mitra B menawar 70.000
        Sanctum::actingAs($mitraA);
        $this->postJson("/api/auctions/{$auctionId}/bid", ['bid_amount' => 55000])->assertStatus(200);

        Sanctum::actingAs($mitraB);
        $this->postJson("/api/auctions/{$auctionId}/bid", ['bid_amount' => 70000])->assertStatus(200);

        // 5. Baru berjalan 1 jam (sisa 8 jam): Mitra B tidak boleh menutup paksa (403), namun Warga boleh Early Close (200)
        $this->travel(1)->hours();

        $this->postJson("/api/auctions/{$auctionId}/close")
            ->assertStatus(403);

        Sanctum::actingAs($warga);
        $this->postJson("/api/auctions/{$auctionId}/close")
            ->assertStatus(200)
            ->assertJsonPath('data.taker_id', $mitraB->id)
            ->assertJsonPath('data.total_price', '70000.00')
            ->assertJsonPath('data.status', OrderStatus::ACCEPTED->value);

        // 6. Pemenang menimbang dan Warga menyetujui -> Dana 70.000 cair ke Warga
        Sanctum::actingAs($mitraB);
        $this->postJson("/api/orders/{$auctionId}/weigh", [
            'actual_weight'      => 15,
            'weighing_photo_url' => '/storage/auctions/timbangan_early.jpg',
        ])->assertStatus(200);

        Sanctum::actingAs($warga);
        $this->postJson("/api/orders/{$auctionId}/approve")->assertStatus(200);

        $this->assertEquals('70000.00', $warga->fresh()->wallet_balance);
        $this->assertEquals('80000.00', $mitraB->fresh()->wallet_balance);
    }

    /**
     * E2E Skenario 7 (Poin 3): Guardrail Edit & Hapus Lelang Berdasarkan Jumlah Penawaran (bids_count)
     */
    public function test_e2e_auction_edit_and_delete_guardrails_by_bid_count(): void
    {
        $warga    = $this->createVerifiedUser(UserRole::WARGA, 0);
        $mitra    = $this->createVerifiedUser(UserRole::MITRA, 150000);
        $category = $this->createCategory(4000);

        Sanctum::actingAs($warga);

        // 1. Warga membuka lelang pertama, mengedit base_price & durasi, lalu menghapusnya saat bids_count === 0
        $res1 = $this->postJson('/api/auctions', [
            'category_id'      => $category->id,
            'estimated_weight' => 10,
            'photo_url'        => '/storage/auctions/lelang1.jpg',
            'latitude'         => -7.2575,
            'longitude'        => 112.7521,
            'base_price'       => 40000,
            'duration_hours'   => 3,
        ])->assertStatus(201);

        $auction1Id = $res1->json('data.id');

        $this->getJson("/api/auctions/{$auction1Id}")
            ->assertStatus(200)
            ->assertJsonPath('meta.can_edit', true)
            ->assertJsonPath('meta.can_delete', true)
            ->assertJsonPath('meta.can_cancel_with_refund', false);

        $this->putJson("/api/auctions/{$auction1Id}", [
            'base_price'       => 45000,
            'estimated_weight' => 12,
            'duration_hours'   => 6,
        ])->assertStatus(200)
          ->assertJsonPath('data.base_price', '45000.00')
          ->assertJsonPath('data.estimated_weight', '12.00');

        $this->deleteJson("/api/auctions/{$auction1Id}")
            ->assertStatus(200);

        $this->assertSoftDeleted('orders', ['id' => $auction1Id]);

        // 2. Warga membuka lelang kedua dan Mitra masuk memberikan penawaran
        $res2 = $this->postJson('/api/auctions', [
            'category_id'      => $category->id,
            'estimated_weight' => 15,
            'photo_url'        => '/storage/auctions/lelang2.jpg',
            'latitude'         => -7.2575,
            'longitude'        => 112.7521,
            'base_price'       => 50000,
            'duration_hours'   => 6,
        ])->assertStatus(201);

        $auction2Id = $res2->json('data.id');

        Sanctum::actingAs($mitra);
        $this->postJson("/api/auctions/{$auction2Id}/bid", ['bid_amount' => 50000])
            ->assertStatus(200);
        $this->assertEquals('100000.00', $mitra->fresh()->wallet_balance);

        // 3. Setelah bids_count > 0: Edit & Hapus langsung wajib ditolak 403 Forbidden
        Sanctum::actingAs($warga);
        $this->getJson("/api/auctions/{$auction2Id}")
            ->assertStatus(200)
            ->assertJsonPath('meta.can_edit', false)
            ->assertJsonPath('meta.can_delete', false)
            ->assertJsonPath('meta.can_cancel_with_refund', true);

        $this->putJson("/api/auctions/{$auction2Id}", [
            'base_price' => 90000,
        ])->assertStatus(403);

        $this->deleteJson("/api/auctions/{$auction2Id}")
            ->assertStatus(403);

        // 4. Pembatalan resmi lelang mengembalikan 100% saldo escrow penawar tertinggi
        $this->postJson("/api/auctions/{$auction2Id}/cancel", [
            'cancel_reason' => 'Barang rusak terkena hujan sebelum lelang selesai',
        ])->assertStatus(200);

        $this->assertEquals('150000.00', $mitra->fresh()->wallet_balance);
        $order2 = Order::find($auction2Id);
        $this->assertEquals(OrderStatus::CANCELED->value, $order2->status instanceof \BackedEnum ? $order2->status->value : $order2->status);
    }
}