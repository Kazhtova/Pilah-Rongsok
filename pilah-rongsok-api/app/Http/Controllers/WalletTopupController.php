<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Models\TopupRequest;
use App\Models\User;
use App\Services\DuitkuService;
use App\Services\GroupContextService;
use App\Services\WalletService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class WalletTopupController extends Controller
{
    protected DuitkuService $duitkuService;
    protected WalletService $walletService;
    protected GroupContextService $groupContext;

    public function __construct(
        DuitkuService $duitkuService,
        WalletService $walletService,
        GroupContextService $groupContext
    ) {
        $this->duitkuService =$duitkuService;
        $this->walletService =$walletService;
        $this->groupContext  =$groupContext;
    }

    /**
     * GET /api/wallet/payment-methods
     * Mengambil daftar kanal pembayaran aktif dari Duitku (VA, QRIS, E-Wallet).
     */
    public function paymentMethods(Request $request)
    {
        $request->validate([
            'amount' => 'nullable|integer|min:10000|max:50000000',
        ]);

        try {
            $amount  = (int) ($request->amount ?? 10000);
            $methods = $this->duitkuService->getPaymentMethods($amount);

            return response()->json([
                'message' => 'Berhasil mengambil daftar metode pembayaran.',
                'data'    => $methods, ], 200); } catch (Exception$e) {
            return response()->json([
                'message' => 'Gagal memuat metode pembayaran dari payment gateway.',
                'error'   => $e->getMessage(),
            ], 502);
        }
    }

    /**
     * POST /api/wallet/topup
     * Membuat invoice top-up baru via Duitku (untuk dompet pribadi atau dompet kelompok jika group_id dikirim).
     */
    public function store(Request $request)
    {
        $validated =$request->validate([
            'amount'         => 'required|integer|min:10000|max:50000000',
            'payment_method' => 'required|string|max:20', // Contoh: BC, M2, SP, NQ
            'group_id'       => 'nullable|integer|exists:groups,id',
        ]);

        // Wajib terverifikasi Admin sebelum kelompok boleh membuat invoice top-up
        $group = $this->groupContext->resolveGroup($request, requireVerified: true);

        try {
            $topupRequest = $this->duitkuService->createInvoice($request->user(),
                (int) $validated['amount'],
                strtoupper($validated['payment_method'])
            );

            if ($group !== null) {$topupRequest->update([
                    'group_id' => $group->id,
                ]);
                $topupRequest->refresh();
            }

            return response()->json([
                'message' => $group !== null
                    ? "Invoice top-up dompet kelompok ({$group->name}) berhasil dibuat. Silakan selesaikan pembayaran sebelum waktu habis."
                    : 'Invoice top-up berhasil dibuat. Silakan selesaikan pembayaran sebelum waktu habis.',
                'data'    => $topupRequest, ], 201); } catch (Exception$e) {
            return response()->json([
                'message' => 'Gagal membuat permintaan top-up.',
                'error'   => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * GET /api/wallet/topup/{merchantOrderId}
     * Mengecek status invoice top-up tertentu sekaligus menyinkronkan status terbaru dari server Duitku.
     */
    public function show(Request $request, string$merchantOrderId)
    {
        $group = $this->groupContext->resolveGroup($request, requireVerified: true);

        $topupQuery = TopupRequest::where('merchant_order_id',$merchantOrderId);

        if ($group !== null) {
            $topupQuery->where('group_id',$group->id);
        } else {
            $topupQuery->where('user_id',$request->user()->id)
                ->whereNull('group_id');
        }

        $topup =$topupQuery->firstOrFail();

        // 1. Jika masih pending, lakukan sinkronisasi aktif ke API Transaction Status Duitku
        if ($topup->status === 'pending') {
            try {
                $duitkuStatus = $this->duitkuService->checkTransactionStatus($topup->merchant_order_id);
                $statusCode   =$duitkuStatus['statusCode'] ?? null;

                if ($statusCode === '00') {
                    // Transaksi sudah lunas di sisi Duitku -> proses kredit saldo secara atomik & idempoten
                    DB::transaction(function () use ($topup,$duitkuStatus) {
                        $lockedTopup = TopupRequest::where('id',$topup->id)->lockForUpdate()->first();

                        if ($lockedTopup && $lockedTopup->status === 'pending') {$lockedTopup->update([
                                'status'           => 'paid',
                                'duitku_reference' => $duitkuStatus['reference'] ?? $lockedTopup->duitku_reference,
                                'paid_at'          => now(),
                            ]);

                            $actor       = User::where('id',$lockedTopup->user_id)->firstOrFail();
                            $targetGroup =$lockedTopup->group_id
                                ? Group::where('id', $lockedTopup->group_id)->lockForUpdate()->first()
                                : null;

                            $description =$targetGroup !== null
                                ? "Top-up dompet kelompok ({$targetGroup->name}) via Duitku ({$lockedTopup->payment_method}) #{$lockedTopup->merchant_order_id}"
                                : "Top-up otomatis via Duitku ({$lockedTopup->payment_method}) #{$lockedTopup->merchant_order_id}";

                            // Kredit saldo masuk ke groups.wallet_balance jika targetGroup ada (tidak menambah saldo pribadi)
                            $this->walletService->topup($actor,
                                (float) $lockedTopup->amount,
                                $description,$targetGroup
                            );
                        }
                    });

                    $topup->refresh();
                } elseif ($statusCode === '02') {
                    $topup->update(['status' => 'failed']);$topup->refresh();
                }
            } catch (Throwable $e) {
                // Jika koneksi ke Duitku timeout/gangguan sementara, tetap lanjutkan pengecekan lokal
            }
        }

        // 2. Tandai otomatis sebagai expired jika melewati batas waktu dan masih pending
        if ($topup->status === 'pending' &&$topup->expires_at && now()->greaterThan($topup->expires_at)) {$topup->update(['status' => 'expired']);
        }

        $currentBalance =$topup->group_id
            ? Group::find($topup->group_id)?->wallet_balance
            : $request->user()->fresh()->wallet_balance;

        return response()->json([
            'message'                => 'Detail status top-up berhasil diambil.',
            'data'                   => $topup,
            'current_wallet_balance' => $currentBalance,
        ], 200);
    }

    /**
     * GET /api/wallet/topup-history
     * Riwayat permintaan top-up (pribadi atau khusus kelompok jika ?group_id=... dikirim).
     */
    public function index(Request $request)
    {
        $group = $this->groupContext->resolveGroup($request, requireVerified: true);

        $query = TopupRequest::latest('created_at');

        if ($group !== null) {$query->with('user:id,name')
                ->where('group_id', $group->id);
        } else {
            $query->where('user_id',$request->user()->id)
                ->whereNull('group_id');
        }

        return response()->json([
            'message' => 'Riwayat top-up berhasil diambil.',
            'data'    => $query->paginate(15),
        ], 200);
    }
}