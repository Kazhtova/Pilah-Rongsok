<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Models\TopupRequest;
use App\Models\User;
use App\Services\DuitkuService;
use App\Services\WalletService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DuitkuWebhookController extends Controller
{
    protected DuitkuService $duitkuService;
    protected WalletService $walletService;

    public function __construct(DuitkuService $duitkuService, WalletService $walletService)
    {
        $this->duitkuService = $duitkuService;
        $this->walletService = $walletService;
    }

    /**
     * POST /api/webhooks/duitku
     * Menerima notifikasi pembayaran dari Duitku (form-urlencoded atau JSON).
     */
    public function handle(Request $request)
    {
        $merchantCode    = (string) $request->input('merchantCode');
        $amount          = (string) $request->input('amount');
        $merchantOrderId = (string) $request->input('merchantOrderId');
        $resultCode      = (string) $request->input('resultCode'); // '00' = Sukses, '01' = Gagal/Pending
        $signature       = (string) $request->input('signature');
        $reference       = (string) $request->input('reference');

        if (empty($merchantCode) || empty($amount) || empty($merchantOrderId) || empty($signature)) {
            return response()->json(['message' => 'Payload callback tidak lengkap.'], 400);
        }

        // 1. Validasi Keaslian Signature MD5 dari Duitku
        if (!$this->duitkuService->verifyCallbackSignature($merchantCode, $amount, $merchantOrderId, $signature)) {
            Log::warning('Duitku Webhook Invalid Signature', [
                'merchantOrderId' => $merchantOrderId,
                'ip'              => $request->ip(),
            ]);

            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        try {
            $responsePayload = DB::transaction(function () use ($merchantOrderId, $resultCode, $reference, $amount) {
                // 2. Kunci baris TopupRequest untuk mencegah race condition
                $topup = TopupRequest::where('merchant_order_id', $merchantOrderId)
                    ->lockForUpdate()
                    ->first();

                if (!$topup) {
                    throw new Exception("Transaksi dengan merchantOrderId {$merchantOrderId} tidak ditemukan.", 404);
                }

                // 3. Idempotency Guard: Jika sudah 'paid', abaikan tanpa menambah saldo lagi
                if ($topup->status === 'paid') {
                    return ['status' => 200, 'message' => 'Callback sudah diproses sebelumnya (Idempotent OK).'];
                }

                // 4. Validasi kecocokan nominal pembayaran
                if ((int) $topup->amount !== (int) $amount) {
                    throw new Exception("Nominal callback ({$amount}) tidak sesuai dengan invoice ({$topup->amount}).", 400);
                }

                // 5. Jika pembayaran sukses ('00'), tambahkan saldo ke dompet kelompok atau dompet pengguna
                if ($resultCode === '00') {
                    $user = User::where('id', $topup->user_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $targetGroup = $topup->group_id
                        ? Group::where('id', $topup->group_id)->lockForUpdate()->firstOrFail()
                        : null;

                    $topup->status           = 'paid';
                    $topup->duitku_reference = $reference ?: $topup->duitku_reference;
                    $topup->paid_at          = now();
                    $topup->save();

                    $description = $targetGroup !== null
                        ? "Top-up dompet kelompok ({$targetGroup->name}) via Duitku ({$topup->payment_method}) #{$topup->merchant_order_id}"
                        : "Top-up otomatis via Duitku ({$topup->payment_method}) #{$topup->merchant_order_id}";

                    // Catat mutasi saldo resmi ke buku besar melalui WalletService
                    $this->walletService->topup(
                        $user,
                        (float) $topup->amount,
                        $description,
                        $targetGroup
                    );

                    return ['status' => 200, 'message' => 'Pembayaran berhasil dikonfirmasi dan saldo ditambahkan.'];
                }

                // 6. Jika resultCode bukan '00' (gagal/dibatalkan), tandai sebagai failed
                $topup->status = 'failed';
                $topup->save();

                return ['status' => 200, 'message' => 'Status transaksi diperbarui menjadi gagal.'];
            });

            return response()->json([
                'message' => $responsePayload['message'],
            ], $responsePayload['status']);
        } catch (Exception $e) {
            Log::error('Duitku Webhook Processing Error: ' . $e->getMessage(), [
                'merchantOrderId' => $merchantOrderId,
            ]);

            $statusCode = in_array($e->getCode(), [400, 404], true) ? $e->getCode() : 500;

            return response()->json([
                'message' => $e->getMessage(),
            ], $statusCode);
        }
    }

    /**
     * SANDBOX HELPER: Simulasi pelunasan otomatis 1-klik untuk pengujian lokal & demo frontend.
     * Hanya dapat berjalan jika APP_ENV=local dan DUITKU_SANDBOX=true.
     */
    public function simulatePayment(Request $request)
    {
        if (!app()->environment('local') || !config('services.duitku.sandbox')) {
            return response()->json([
                'message' => 'Endpoint simulasi hanya tersedia pada mode local & sandbox.',
            ], 403);
        }

        $validated = $request->validate([
            'merchant_order_id' => ['required', 'string', 'exists:topup_requests,merchant_order_id'],
        ]);

        $topup = TopupRequest::where('merchant_order_id', $validated['merchant_order_id'])->firstOrFail();

        if ($topup->status === 'paid') {
            return response()->json([
                'message' => 'Transaksi ini sudah berstatus lunas (paid).',
                'data'    => $topup,
            ], 200);
        }

        $merchantCode = (string) config('services.duitku.merchant_code');
        $apiKey       = (string) config('services.duitku.api_key');
        $amount       = (string) ((int) $topup->amount);
        $signature    = md5($merchantCode . $amount . $topup->merchant_order_id . $apiKey);

        $simulatedRequest = Request::create(
            '/api/webhooks/duitku',
            'POST',
            [
                'merchantCode'    => $merchantCode,
                'amount'          => $amount,
                'merchantOrderId' => $topup->merchant_order_id,
                'productDetail'   => 'Top-up Saldo Dompet Pilah Rongsok',
                'additionalParam' => (string) $topup->user_id,
                'paymentCode'     => $topup->payment_method,
                'resultCode'      => '00',
                'merchantUserId'  => (string) $topup->user_id,
                'reference'       => $topup->duitku_reference ?? ('SIM-' . now()->timestamp),
                'signature'       => $signature,
            ]
        );

        $webhookResponse = $this->handle($simulatedRequest);

        return response()->json([
            'message'           => 'Simulasi pelunasan Duitku berhasil diproses melalui webhook asli.',
            'webhook_status'    => $webhookResponse->getStatusCode(),
            'merchant_order_id' => $topup->merchant_order_id,
            'amount'            => $topup->amount,
        ], 200);
    }
}