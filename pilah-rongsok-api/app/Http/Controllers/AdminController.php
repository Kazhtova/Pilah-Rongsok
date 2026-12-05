<?php

namespace App\Http\Controllers;

use App\Enums\KycStatus;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\AdminAuditLog;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\User;
use App\Services\WalletService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Enum;

class AdminController extends Controller
{
    protected WalletService $walletService;

    public function __construct(WalletService $walletService)
    {
        $this->walletService = $walletService;
    }

    /**
     * GET /api/admin/users
     * Daftar pengguna dengan filter role, is_verified, kyc_status, dan search untuk antrean verifikasi.
     */
    public function indexUsers(Request $request)
    {
        $validated = $request->validate([
            'role'        => 'nullable|in:warga,mitra',
            'is_verified' => 'nullable|in:true,false,1,0',
            'kyc_status'  => 'nullable|in:unverified,pending,approved,rejected',
            'search'      => 'nullable|string|max:100',
            'per_page'    => 'nullable|integer|min:5|max:100',
        ]);

        $query = User::query();

        if (!empty($validated['role'])) {
            $query->where('role', $validated['role']);
        }

        if (isset($validated['is_verified'])) {
            $isVerified = filter_var($validated['is_verified'], FILTER_VALIDATE_BOOLEAN);
            $query->where('is_verified', $isVerified);
        }

        if (!empty($validated['kyc_status'])) {
            $query->where('kyc_status', $validated['kyc_status']);
        }

        if (!empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name', 'ilike', "%{$search}%")
                  ->orWhere('email', 'ilike', "%{$search}%")
                  ->orWhere('phone', 'ilike', "%{$search}%");
            });
        }

        $users = $query->latest('created_at')
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'message' => 'Berhasil mengambil daftar pengguna.',
            'data'    => $users,
        ]);
    }

    /**
     * GET /api/admin/users/{id}
     * Detail lengkap pengguna beserta URL dokumen KYC (Supabase S3) untuk peninjauan Admin.
     */
    public function showUser($id)
    {
        $user = User::with('sanction')
            ->withCount(['createdOrders', 'takenOrders'])
            ->findOrFail($id);

        $kycFullUrl = null;
        if (!empty($user->kyc_document_url)) {
            $disk       = (string) config('filesystems.default', 'public');
            $kycFullUrl = str_starts_with($user->kyc_document_url, 'http')
                ? $user->kyc_document_url
                : Storage::disk($disk)->url($user->kyc_document_url);
        }

        return response()->json([
            'message' => 'Berhasil mengambil detail pengguna.',
            'data'    => array_merge($user->toArray(), [
                'kyc_document_full_url' => $kycFullUrl,
            ]),
        ]);
    }

    /**
     * FR-F7: Top-up Saldo Simulasi oleh Super Admin
     */
    public function topup(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'amount'  => 'required|numeric|min:1000',
        ]);

        try {
            $freshUser = DB::transaction(function () use ($request) {
                $admin = $request->user('admin');
                $user  = User::lockForUpdate()->findOrFail($request->user_id);

                $beforeBalance = $user->wallet_balance;

                $this->walletService->topup(
                    $user,
                    $request->amount,
                    'Topup oleh Admin #' . $admin->id . ' (' . $admin->name . ')'
                );

                $updatedUser = $user->fresh();

                $this->recordAuditLog(
                    $request,
                    'wallet.topup',
                    $updatedUser,
                    ['wallet_balance' => $beforeBalance],
                    [
                        'wallet_balance' => $updatedUser->wallet_balance,
                        'amount_added'   => (float) $request->amount,
                    ]
                );

                return $updatedUser;
            });

            return response()->json([
                'message' => 'Top-up berhasil.',
                'data'    => $freshUser,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'message' => 'Top-up gagal.',
                'error'   => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * FR-A9: Pendaftaran Dibantu Admin
     */
    public function assistedRegister(Request $request)
    {
        $validated = $request->validate([
            'phone' => 'required|string|max:20|unique:users,phone',
            'email' => 'required|email|unique:users,email',
            'role'  => ['required', new Enum(UserRole::class)],
            'name'  => 'required|string|max:255',
        ]);

        $needsKyc = $validated['role'] === UserRole::MITRA->value;

        $user = DB::transaction(function () use ($request, $validated, $needsKyc) {
            $createdUser = User::create([
                'name'        => $validated['name'],
                'phone'       => $validated['phone'],
                'email'       => $validated['email'],
                'role'        => $validated['role'],
                'kyc_status'  => $needsKyc ? KycStatus::UNVERIFIED->value : null,
                'is_verified' => false,
            ]);

            $this->recordAuditLog(
                $request,
                'user.assisted_register',
                $createdUser,
                null,
                $createdUser->only([
                    'id',
                    'name',
                    'email',
                    'phone',
                    'role',
                    'kyc_status',
                    'is_verified',
                ])
            );

            return $createdUser;
        });

        return response()->json([
            'message' => 'Pendaftaran dibantu berhasil. Pengguna dapat langsung login dengan menekan Request OTP via Email.',
            'data'    => $user,
        ], 201);
    }

    /**
     * Admin menyetujui atau menolak pengajuan KYC / Upgrade user dari Warga ke Mitra / Verifikasi Akun.
     */
    public function verifyUser(Request $request, $userId)
    {
        $request->validate([
            'status' => 'nullable|in:approved,rejected',
            'action' => 'nullable|in:approve,reject',
            'notes'  => 'nullable|string|max:255',
        ]);

        $rawAction = $request->input('status') ?? $request->input('action');

        if (!$rawAction) {
            return response()->json([
                'message' => 'The status or action field is required.',
                'errors'  => ['status' => ['The status field is required.']],
            ], 422);
        }

        $isApproved = in_array($rawAction, ['approved', 'approve'], true);
        $newStatus  = $isApproved ? KycStatus::APPROVED : KycStatus::REJECTED;

        $targetUser = User::findOrFail($userId);

        try {
            $updatedUser = DB::transaction(function () use ($targetUser, $newStatus, $isApproved, $request) {
                $user = User::lockForUpdate()->findOrFail($targetUser->id);

                // Validasi ulang syarat grup & transaksi aktif di dalam lock transaksi
                if ($isApproved && $user->role === UserRole::WARGA && !empty($user->kyc_document_url)) {
                    if (GroupMember::where('user_id', $user->id)->exists()) {
                        throw new \RuntimeException('Gagal menyetujui upgrade: pengguna masih terdaftar di dalam kelompok.');
                    }

                    $activeStatuses = [
                        OrderStatus::PENDING->value,
                        OrderStatus::ACCEPTED->value,
                        OrderStatus::ESCROW_LOCKED->value,
                        OrderStatus::BIDDING_ACTIVE->value,
                    ];

                    $hasActiveOrders = Order::whereIn('status', $activeStatuses)
                        ->where(function ($q) use ($user) {
                            $q->where('creator_id', $user->id)
                              ->orWhere('taker_id', $user->id);
                        })
                        ->exists();

                    if ($hasActiveOrders) {
                        throw new \RuntimeException('Gagal menyetujui upgrade: pengguna masih memiliki pesanan atau lelang yang sedang berjalan.');
                    }
                }

                $beforeState = [
                    'role'        => $user->role instanceof \BackedEnum ? $user->role->value : $user->role,
                    'kyc_status'  => $user->kyc_status instanceof \BackedEnum ? $user->kyc_status->value : $user->kyc_status,
                    'is_verified' => $user->is_verified,
                ];

                $isRoleUpgraded   = false;
                $user->kyc_status = $newStatus;

                if ($isApproved) {
                    $user->is_verified = true;

                    if ($user->role === UserRole::WARGA && !empty($user->kyc_document_url)) {
                        $user->role     = UserRole::MITRA;
                        $isRoleUpgraded = true;
                    }
                } else {
                    // Jika Warga ditolak upgrade-nya, pertahankan is_verified = true agar akun Warganya tidak terblokir
                    $user->is_verified = $user->role === UserRole::WARGA;
                }

                if (Schema::hasColumn('users', 'requested_role')) {
                    $user->requested_role = null;
                }

                $user->save();

                // Putuskan sesi token lama jika role berubah agar frontend otomatis memuat ulang peran Mitra
                if ($isRoleUpgraded) {
                    $user->tokens()->delete();
                }

                $afterState = [
                    'role'        => $user->role instanceof \BackedEnum ? $user->role->value : $user->role,
                    'kyc_status'  => $user->kyc_status instanceof \BackedEnum ? $user->kyc_status->value : $user->kyc_status,
                    'is_verified' => $user->is_verified,
                    'notes'       => $request->input('notes'),
                ];

                $actionKey  = $isApproved ? 'approve' : 'reject';
                $actionName = $isRoleUpgraded ? 'user.upgrade_mitra_' . $actionKey : 'user.kyc_' . $actionKey;

                $this->recordAuditLog(
                    $request,
                    $actionName,
                    $user,
                    $beforeState,
                    $afterState
                );

                return $user;
            });
        } catch (\RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'message' => 'Status verifikasi pengguna berhasil diperbarui.',
            'data'    => $updatedUser->fresh(),
        ], 200);
    }

    /**
     * Monitoring Riwayat Audit Log oleh Super Admin
     */
    public function auditLogs(Request $request)
    {
        $logs = AdminAuditLog::with('admin:id,name,email,admin_role')
            ->when($request->action, fn ($q, $action) => $q->where('action', $action))
            ->when($request->subject_id, fn ($q, $subjectId) => $q->where('subject_id', $subjectId))
            ->latest('created_at')
            ->paginate(20);

        return response()->json([
            'message' => 'Berhasil mengambil log audit admin.',
            'data'    => $logs,
        ]);
    }

    /**
     * Helper internal untuk mencatat jejak audit ke tabel admin_audit_logs
     */
    private function recordAuditLog(Request $request, string $action, User $subject, ?array $before, ?array $after): void
    {
        $admin = $request->user('admin');

        AdminAuditLog::create([
            'admin_id'     => $admin?->id,
            'action'       => $action,
            'subject_type' => $subject->getMorphClass(),
            'subject_id'   => $subject->id,
            'before'       => $before,
            'after'        => $after,
            'ip_address'   => $request->ip(),
            'created_at'   => now(),
        ]);
    }
}