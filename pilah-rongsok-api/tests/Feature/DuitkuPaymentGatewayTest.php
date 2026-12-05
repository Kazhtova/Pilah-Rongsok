<?php

namespace Tests\Feature;

use App\Enums\KycStatus;
use App\Enums\UserRole;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\TopupRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DuitkuPaymentGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected string $merchantCode = 'DS99999';
    protected string $apiKey       = 'test_secret_api_key_12345';

    protected function setUp(): void
    {
        parent::setUp();

        // Set kredensial dummy untuk environment testing
        Config::set('services.duitku.merchant_code', $this->merchantCode);
        Config::set('services.duitku.api_key', $this->apiKey);
        Config::set('services.duitku.sandbox', true);
        Config::set('services.duitku.callback_url', 'https://pilahrongsok.com/api/webhooks/duitku');
        Config::set('services.duitku.return_url', 'https://pilahrongsok.com/payment/return');
    }

    public function test_user_can_create_duitku_topup_invoice(): void
    {
        Http::fake([
            'sandbox.duitku.com/webapi/api/merchant/v2/inquiry' => Http::response([
                'merchantCode'  => $this->merchantCode,
                'reference'     => 'DS999992611180001',
                'paymentUrl'    => 'https://sandbox.duitku.com/topup/pay/DS999992611180001',
                'vaNumber'      => '8801234567890',
                'amount'        => '50000',
                'statusCode'    => '00',
                'statusMessage' => 'SUCCESS',
            ], 200),
        ]);

        $mitra = User::create([
            'name'        => 'Mitra Duitku Satu',
            'email'       => 'mitra.duitku1@example.com',
            'phone'       => '081234567891',
            'role'        => UserRole::MITRA,
            'kyc_status'  => KycStatus::APPROVED,
            'is_verified' => true,
        ]);

        Sanctum::actingAs($mitra, ['*']);

        $response = $this->postJson('/api/wallet/topup', [
            'amount'         => 50000,
            'payment_method' => 'BC',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.duitku_reference', 'DS999992611180001')
            ->assertJsonPath('data.va_number', '8801234567890');

        $this->assertDatabaseHas('topup_requests', [
            'user_id'          => $mitra->id,
            'amount'           => 50000,
            'payment_method'   => 'BC',
            'status'           => 'pending',
            'duitku_reference' => 'DS999992611180001',
        ]);
    }

    public function test_valid_duitku_webhook_credits_wallet_balance_and_is_idempotent(): void
    {
        $mitra = User::create([
            'name'        => 'Mitra Duitku Dua',
            'email'       => 'mitra.duitku2@example.com',
            'phone'       => '081234567892',
            'role'        => UserRole::MITRA,
            'kyc_status'  => KycStatus::APPROVED,
            'is_verified' => true,
        ]);

        // Set saldo awal secara eksplisit karena wallet_balance dilindungi dari mass-assignment
        $mitra->wallet_balance = 10000;
        $mitra->save();

        $merchantOrderId = 'TOPUP-' . $mitra->id . '-1731900001-ABCD';
        $amount          = 100000;

        $topup = TopupRequest::create([
            'user_id'           => $mitra->id,
            'merchant_order_id' => $merchantOrderId,
            'duitku_reference'  => 'REF-DUITKU-001',
            'payment_method'    => 'BC',
            'amount'            => $amount,
            'status'            => 'pending',
            'expires_at'        => now()->addHour(),
        ]);

        // Hitung signature MD5 resmi callback Duitku: MD5(merchantCode + amount + merchantOrderId + apiKey)
        $validSignature = md5($this->merchantCode . $amount . $merchantOrderId . $this->apiKey);

        $callbackPayload = [
            'merchantCode'    => $this->merchantCode,
            'amount'          => (string) $amount,
            'merchantOrderId' => $merchantOrderId,
            'productDetail'   => 'Top-up Saldo Dompet Pilah Rongsok',
            'additionalParam' => (string) $mitra->id,
            'paymentCode'     => 'BC',
            'resultCode'      => '00',
            'merchantUserId'  => $mitra->email,
            'reference'       => 'REF-DUITKU-001',
            'signature'       => $validSignature,
        ];

        // 1. Kirim webhook pertama kali -> Saldo harus bertambah 100.000 (total 110.000)
        $this->post('/api/webhooks/duitku', $callbackPayload)
            ->assertStatus(200);

        $this->assertEquals(110000, (float) $mitra->fresh()->wallet_balance);
        $this->assertEquals('paid', $topup->fresh()->status);
        $this->assertNotNull($topup->fresh()->paid_at);

        // 2. Uji Idempotency: Kirim ulang webhook yang identik -> Saldo TIDAK boleh bertambah dua kali
        $this->post('/api/webhooks/duitku', $callbackPayload)
            ->assertStatus(200)
            ->assertJsonPath('message', 'Callback sudah diproses sebelumnya (Idempotent OK).');

        $this->assertEquals(110000, (float) $mitra->fresh()->wallet_balance);
    }

    public function test_duitku_webhook_rejects_invalid_signature_with_403(): void
    {
        $mitra = User::create([
            'name'        => 'Mitra Duitku Tiga',
            'email'       => 'mitra.duitku3@example.com',
            'phone'       => '081234567893',
            'role'        => UserRole::MITRA,
            'kyc_status'  => KycStatus::APPROVED,
            'is_verified' => true,
        ]);

        $merchantOrderId = 'TOPUP-' . $mitra->id . '-1731900002-FAKE';

        TopupRequest::create([
            'user_id'           => $mitra->id,
            'merchant_order_id' => $merchantOrderId,
            'payment_method'    => 'BC',
            'amount'            => 50000,
            'status'            => 'pending',
        ]);

        $this->post('/api/webhooks/duitku', [
            'merchantCode'    => $this->merchantCode,
            'amount'          => '50000',
            'merchantOrderId' => $merchantOrderId,
            'resultCode'      => '00',
            'signature'       => 'signature_palsu_tidak_valid',
        ])->assertStatus(403);

        // Saldo mutlak tidak berubah
        $this->assertEquals(0, (float) $mitra->fresh()->wallet_balance);
    }

    public function test_verified_group_topup_invoice_and_webhook_credits_group_wallet_only(): void
    {
        Http::fake([
            'sandbox.duitku.com/webapi/api/merchant/v2/inquiry' => Http::response([
                'merchantCode'  => $this->merchantCode,
                'reference'     => 'DS999992611180009',
                'paymentUrl'    => 'https://sandbox.duitku.com/topup/pay/DS999992611180009',
                'vaNumber'      => '8809876543210',
                'amount'        => '150000',
                'statusCode'    => '00',
                'statusMessage' => 'SUCCESS',
            ], 200),
        ]);

        $leader = User::create([
            'name'        => 'Leader Kelompok Duitku',
            'email'       => 'leader.duitku@example.com',
            'phone'       => '081234567894',
            'role'        => UserRole::WARGA,
            'kyc_status'  => KycStatus::APPROVED,
            'is_verified' => true,
        ]);
        $leader->forceFill(['wallet_balance' => '25000.00'])->save();

        $member = User::create([
            'name'        => 'Member Kelompok Duitku',
            'email'       => 'member.duitku@example.com',
            'phone'       => '081234567895',
            'role'        => UserRole::WARGA,
            'kyc_status'  => KycStatus::APPROVED,
            'is_verified' => true,
        ]);
        $member->forceFill(['wallet_balance' => '15000.00'])->save();

        $group = Group::create([
            'name'             => 'Bank Sampah Sejahtera',
            'institution_type' => 'bank_sampah',
            'leader_id'        => $leader->id,
            'address_notes'    => 'Jl. Gebang Putih, Surabaya',
            'kyc_document_url' => '/storage/group-documents/sk_sejahtera.jpg',
            'kyc_status'       => KycStatus::APPROVED,
            'is_verified'      => true,
            'wallet_balance'   => '50000.00',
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

        Sanctum::actingAs($member, ['*']);

        $topupRes = $this->postJson('/api/wallet/topup', [
            'amount'         => 150000,
            'payment_method' => 'BC',
            'group_id'       => $group->id,
        ])->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.duitku_reference', 'DS999992611180009');

        $merchantOrderId = $topupRes->json('data.merchant_order_id');
        $amount          = 150000;

        $this->assertDatabaseHas('topup_requests', [
            'user_id'           => $member->id,
            'group_id'          => $group->id,
            'merchant_order_id' => $merchantOrderId,
            'amount'            => $amount,
            'status'            => 'pending',
        ]);

        $validSignature = md5($this->merchantCode . $amount . $merchantOrderId . $this->apiKey);

        $callbackPayload = [
            'merchantCode'    => $this->merchantCode,
            'amount'          => (string) $amount,
            'merchantOrderId' => $merchantOrderId,
            'productDetail'   => 'Top-up Saldo Dompet Kelompok Pilah Rongsok',
            'additionalParam' => (string) $member->id,
            'paymentCode'     => 'BC',
            'resultCode'      => '00',
            'merchantUserId'  => $member->email,
            'reference'       => 'DS999992611180009',
            'signature'       => $validSignature,
        ];

        $this->post('/api/webhooks/duitku', $callbackPayload)
            ->assertStatus(200);

        $topup = TopupRequest::where('merchant_order_id', $merchantOrderId)->firstOrFail();

        $this->assertEquals('paid', $topup->status);
        $this->assertNotNull($topup->paid_at);
        $this->assertEquals('200000.00', (string) $group->fresh()->wallet_balance);
        $this->assertEquals('25000.00', (string) $leader->fresh()->wallet_balance);
        $this->assertEquals('15000.00', (string) $member->fresh()->wallet_balance);

        // Uji Idempotency webhook kelompok: saldo kelompok tidak boleh bertambah dua kali
        $this->post('/api/webhooks/duitku', $callbackPayload)
            ->assertStatus(200)
            ->assertJsonPath('message', 'Callback sudah diproses sebelumnya (Idempotent OK).');

        $this->assertEquals('200000.00', (string) $group->fresh()->wallet_balance);
    }
}