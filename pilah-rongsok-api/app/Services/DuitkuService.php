<?php

namespace App\Services;

use App\Models\TopupRequest;
use App\Models\User;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class DuitkuService
{
    protected string $merchantCode;
    protected string $apiKey;
    protected bool $isSandbox;
    protected string $baseUrl;
    protected string $callbackUrl;
    protected string $returnUrl;

    public function __construct()
    {
        $this->merchantCode = (string) config('services.duitku.merchant_code');
        $this->apiKey       = (string) config('services.duitku.api_key');
        $this->isSandbox    = (bool) config('services.duitku.sandbox', true);
        $this->callbackUrl  = (string) config('services.duitku.callback_url');
        $this->returnUrl    = (string) config('services.duitku.return_url');

        // Otomatis memilih URL Sandbox atau Production berdasarkan config/services.php
        $this->baseUrl = $this->isSandbox
            ? 'https://sandbox.duitku.com/webapi/api/merchant'
            : 'https://passport.duitku.com/webapi/api/merchant';
    }

    /**
     * Mengambil daftar metode pembayaran aktif dari Duitku berdasarkan nominal transaksi.
     */
    public function getPaymentMethods(int $amount = 10000): array
    {
        $datetime  = now()->format('Y-m-d H:i:s');
        // Rumus signature Get Payment Method Duitku: SHA256(merchantcode + paymentAmount + datetime + apiKey)
        $signature = hash('sha256', $this->merchantCode . $amount . $datetime . $this->apiKey);

        $response = Http::timeout(15)->post("{$this->baseUrl}/paymentmethod/getpaymentmethod", [
            'merchantcode' => $this->merchantCode,
            'amount'       => $amount,
            'datetime'     => $datetime,
            'signature'    => $signature,
        ]);

        if ($response->failed() || ($response->json('responseCode') !== '00')) {
            throw new Exception(
                'Gagal mengambil daftar metode pembayaran Duitku: ' . ($response->json('responseMessage') ?? $response->body())
            );
        }

        return $response->json('paymentFee', []);
    }

    /**
     * Membuat Invoice Top-Up ke Duitku (V2 Inquiry) dan menyimpannya ke tabel topup_requests.
     */
    public function createInvoice(User $user, int $amount, string $paymentMethod, int $expiryPeriodMinutes = 60): TopupRequest
    {
        if (empty($this->merchantCode) || empty($this->apiKey)) {
            throw new Exception('Kredensial Duitku (DUITKU_MERCHANT_CODE / DUITKU_API_KEY) belum dikonfigurasi.');
        }

        // Format ID pesanan unik: TOPUP-{userId}-{timestamp}-{random}
        $merchantOrderId = 'TOPUP-' . $user->id . '-' . now()->timestamp . '-' . strtoupper(Str::random(4));

        // Rumus signature V2 Inquiry Duitku: MD5(merchantCode + merchantOrderId + paymentAmount + apiKey)
        $signature = md5($this->merchantCode . $merchantOrderId . $amount . $this->apiKey);

        $payload = [
            'merchantCode'    => $this->merchantCode,
            'paymentAmount'   => $amount,
            'paymentMethod'   => $paymentMethod,
            'merchantOrderId' => $merchantOrderId,
            'productDetails'  => 'Top-up Saldo Dompet Pilah Rongsok',
            'additionalParam' => (string) $user->id,
            'merchantUserInfo'=> $user->email,
            'customerVaName'  => Str::limit($user->name, 20, ''),
            'email'           => $user->email,
            'phoneNumber'     => $user->phone ?? '081200000000',
            'callbackUrl'     => $this->callbackUrl,
            'returnUrl'       => $this->returnUrl,
            'signature'       => $signature,
            'expiryPeriod'    => $expiryPeriodMinutes,
        ];

        $response = Http::timeout(20)->post("{$this->baseUrl}/v2/inquiry", $payload);

        $data = $response->json();

        if ($response->failed() || ($data['statusCode'] ?? null) !== '00') {
            $errorMsg = $data['statusMessage'] ?? $data['Message'] ?? 'Terjadi kesalahan saat menghubungi Duitku Gateway.';
            throw new Exception("Duitku Inquiry Gagal: {$errorMsg}");
        }

        // Simpan catatan invoice ke tabel topup_requests (status awal: pending)
        return TopupRequest::create([
            'user_id'           => $user->id,
            'merchant_order_id' => $merchantOrderId,
            'duitku_reference'  => $data['reference'] ?? null,
            'payment_method'    => $paymentMethod,
            'amount'            => $amount,
            'fee'               => 0,
            'payment_url'       => $data['paymentUrl'] ?? null,
            'va_number'         => $data['vaNumber'] ?? null,
            'qr_string'         => $data['qrString'] ?? null,
            'status'            => 'pending',
            'expires_at'        => now()->addMinutes($expiryPeriodMinutes),
        ]);
    }

    /**
     * Memverifikasi keaslian Signature Callback/Webhook dari server Duitku.
     * Rumus resmi Duitku Callback: MD5(merchantCode + amount + merchantOrderId + apiKey)
     */
    public function verifyCallbackSignature(string $merchantCode, string $amount, string $merchantOrderId, string $receivedSignature): bool
    {
        if ($merchantCode !== $this->merchantCode) {
            return false;
        }

        $expectedSignature = md5($this->merchantCode . $amount . $merchantOrderId . $this->apiKey);

        // Gunakan hash_equals untuk mencegah timing attack
        return hash_equals(strtolower($expectedSignature), strtolower($receivedSignature));
    }

    /**
     * Mengecek status transaksi langsung ke server Duitku (Transaction Status API).
     * Rumus resmi signature: MD5(merchantCode + merchantOrderId + apiKey)
     */
    public function checkTransactionStatus(string $merchantOrderId): array
    {
        $signature = md5($this->merchantCode . $merchantOrderId . $this->apiKey);

        $response = Http::timeout(15)->post("{$this->baseUrl}/transactionStatus", [
            'merchantCode'    => $this->merchantCode,
            'merchantOrderId' => $merchantOrderId,
            'signature'       => $signature,
        ]);

        if ($response->failed()) {
            throw new Exception('Gagal memeriksa status transaksi ke Duitku: ' . $response->body());
        }

        return $response->json() ?? [];
    }
}