<?php

namespace App\Http\Controllers;

use App\Enums\KycStatus;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Mail\OtpMail;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class AuthController extends Controller
{
    /**
     * POST /auth/register
     * Alur: Validasi Dinamis per Role (Warga / Mitra) -> Upload File KYC ke Supabase S3 (Jika Mitra) -> Insert DB -> Generate OTP -> Kirim Email.
     */
    public function register(Request $request)
    {
        $rules = [
            'role'  => 'required|in:warga,mitra',
            'name'  => 'required|string|max:255',
            'phone' => 'required|string|max:20|unique:users,phone',
            'email' => 'required|string|email|unique:users,email',
        ];

        if ($request->role === 'mitra') {
            $rules['kyc_document'] = 'required|image|mimes:jpeg,png,jpg|max:2048';
        }

        $validated = $request->validate($rules);

        $disk           = (string) config('filesystems.default', 'public');
        $uploadedPath   = null;
        $kycDocumentUrl = null;

        if ($request->hasFile('kyc_document')) {
            $uploadedPath   = $request->file('kyc_document')->store('kyc-documents', $disk);
            $kycDocumentUrl = Storage::disk($disk)->url($uploadedPath);
        }

        try {
            $user = User::create([
                'name'             => $validated['name'],
                'email'            => $validated['email'],
                'role'             => $validated['role'],
                'phone'            => $validated['phone'],
                'kyc_document_url' => $kycDocumentUrl,
                'kyc_status'       => $validated['role'] === 'mitra' ? KycStatus::UNVERIFIED : null,
                'is_verified'      => $validated['role'] === 'warga', 
            ]);
        } catch (\Throwable $e) {
            if ($uploadedPath !== null && Storage::disk($disk)->exists($uploadedPath)) {
                Storage::disk($disk)->delete($uploadedPath);
            }

            throw $e;
        }

        return $this->sendOtpToEmail($user->email, 'Registrasi berhasil. Kode OTP telah dikirim ke email Anda.');
    }

    /**
     * POST /auth/request-otp
     * Alur: Validasi Email Terdaftar -> Generate OTP -> Kirim Email.
     */
    public function requestOtp(Request $request)
    {
        $request->validate([
            'email' => 'required|email|exists:users,email',
        ]);

        return $this->sendOtpToEmail($request->email, 'Kode OTP untuk login telah dikirim ke email Anda.');
    }

    /**
     * POST /auth/verify-otp
     * Alur: Validasi Email & OTP -> Hapus Cache OTP -> Generate Sanctum Token -> Return Data User + Token (Redirect Dashboard).
     */
    public function verifyOtp(Request $request)
    {
        $request->validate([
            'email' => 'required|email|exists:users,email',
            'otp'   => 'required|numeric',
        ]);

        // 1. Ambil OTP dari Cache (berdasarkan email)
        $cachedOtp = Cache::get('otp_' . $request->email);

        // 2. Validasi Kesesuaian OTP
        if (!$cachedOtp || $cachedOtp != $request->otp) {
            return response()->json(['message' => 'Kode OTP tidak valid atau sudah kadaluarsa.'], 401);
        }

        // 3. OTP Valid, hapus dari cache agar tidak bisa dipakai lagi (One Time Use)
        Cache::forget('otp_' . $request->email);

        // 4. Ambil Data User dan Buat Sanctum Token
        $user = User::where('email', $request->email)->first();

        $roleName = $user->role instanceof \BackedEnum ? $user->role->value : (string) $user->role;
        $token    = $user->createToken('auth_token_' . $roleName)->plainTextToken;

        // 5. Kembalikan Respon untuk Kebutuhan Redirect ke Home/Dashboard di Frontend
        return response()->json([
            'message'      => 'Login / Verifikasi berhasil.',
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'user'         => $user,
        ], 200);
    }

    /**
     * POST /auth/logout (Wajib auth:sanctum)
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Berhasil logout.',
        ]);
    }

    /**
     * Men-generate 6 digit angka, menyimpannya di Cache (5 menit), lalu mengirim via SMTP.
     */
    private function sendOtpToEmail($email, $successMessage)
    {
        $otp = rand(100000, 999999);

        Cache::put('otp_' . $email, $otp, now()->addMinutes(5));

        try {
            Mail::to($email)->send(new OtpMail($otp));
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Gagal mengirim email OTP. Silakan periksa koneksi atau konfigurasi SMTP.',
                'error'   => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => $successMessage,
        ], 200);
    }

    /**
     * POST /auth/reupload-kyc
     */
    public function reuploadKyc(Request $request)
    {
        $user = $request->user();

        if ($user->role !== UserRole::MITRA && empty($user->kyc_status)) {
            return response()->json([
                'message' => 'Role Warga tidak memerlukan unggah dokumen KYC.',
            ], 403);
        }

        if ($user->kyc_status === KycStatus::APPROVED && $user->is_verified) {
            return response()->json([
                'message' => 'Dokumen KYC Anda sudah disetujui Admin dan tidak perlu diunggah ulang.',
            ], 422);
        }

        if ($user->role === UserRole::WARGA && $blockedResponse = $this->checkWargaUpgradeEligibility($user)) {
            return $blockedResponse;
        }

        $request->validate([
            'kyc_document' => 'required|image|mimes:jpeg,png,jpg|max:2048',
        ]);

        $this->deleteOldKycFile($user->kyc_document_url);

        $disk           = (string) config('filesystems.default', 'public');
        $path           = $request->file('kyc_document')->store('kyc-documents', $disk);
        $kycDocumentUrl = Storage::disk($disk)->url($path);

        $user->update([
            'kyc_document_url' => $kycDocumentUrl,
            'kyc_status'       => $user->role === UserRole::WARGA ? KycStatus::PENDING : KycStatus::UNVERIFIED,
            'is_verified'      => $user->role === UserRole::WARGA,
        ]);

        return response()->json([
            'message' => 'Dokumen KYC baru berhasil diunggah. Menunggu peninjauan ulang oleh Admin.',
            'data'    => $user->fresh(),
        ], 200);
    }

    /**
     * POST /auth/upgrade-to-mitra
     * Pengajuan upgrade role dari Warga ke Mitra dengan mengunggah foto KTP.
     */
    public function upgradeToMitra(Request $request)
    {
        $user = $request->user();

        if ($user->role !== UserRole::WARGA) {
            return response()->json([
                'message' => 'Hanya akun ber-role Warga yang dapat mengajukan upgrade ke Mitra.',
            ], 403);
        }

        if ($user->kyc_status === KycStatus::PENDING) {
            return response()->json([
                'message' => 'Pengajuan upgrade Anda sedang ditinjau oleh Admin. Mohon menunggu persetujuan.',
            ], 400);
        }

        // Cek kelayakan: tidak boleh tergabung di grup dan tidak boleh ada transaksi/lelang berjalan
        if ($blockedResponse = $this->checkWargaUpgradeEligibility($user)) {
            return $blockedResponse;
        }

        $validated = $request->validate([
            'kyc_document'     => 'required_without:kyc_document_url|image|mimes:jpeg,png,jpg|max:2048',
            'kyc_document_url' => 'required_without:kyc_document|string|max:500',
        ]);

        $this->deleteOldKycFile($user->kyc_document_url);

        $disk = (string) config('filesystems.default', 'public');

        if ($request->hasFile('kyc_document')) {
            $path           = $request->file('kyc_document')->store('kyc-documents', $disk);
            $kycDocumentUrl = Storage::disk($disk)->url($path);
        } else {
            $kycDocumentUrl = $validated['kyc_document_url'];
        }

        $user->kyc_document_url = $kycDocumentUrl;
        $user->kyc_status       = KycStatus::PENDING;

        if (Schema::hasColumn('users', 'requested_role')) {
            $user->requested_role = UserRole::MITRA->value;
        }

        $user->save();

        return response()->json([
            'message' => 'Pengajuan upgrade ke Mitra berhasil dikirim. Selama menunggu verifikasi Admin, Anda tetap dapat menggunakan fitur Warga seperti biasa.',
            'data'    => $user->fresh(),
        ], 200);
    }

    /**
     * Memastikan Warga tidak terikat pada kelompok maupun transaksi aktif sebelum mengajukan upgrade ke Mitra.
     */
    private function checkWargaUpgradeEligibility(User $user)
    {
        if (GroupMember::where('user_id', $user->id)->exists()) {
            return response()->json([
                'message' => 'Anda masih terdaftar sebagai anggota atau ketua kelompok. Keluar dari seluruh kelompok terlebih dahulu sebelum mengajukan upgrade ke Mitra.',
            ], 422);
        }

        $activeStatuses = [
            OrderStatus::PENDING->value,
            OrderStatus::ACCEPTED->value,
            OrderStatus::ESCROW_LOCKED->value,
            OrderStatus::BIDDING_ACTIVE->value,
        ];

        $hasActiveOrders = Order::whereIn('status', $activeStatuses)
            ->where(function ($query) use ($user) {
                $query->where('creator_id', $user->id)
                    ->orWhere('taker_id', $user->id);
            })
            ->exists();

        if ($hasActiveOrders) {
            return response()->json([
                'message' => 'Selesaikan atau batalkan seluruh pesanan dan lelang aktif Anda terlebih dahulu sebelum mengajukan upgrade ke Mitra.',
            ], 422);
        }

        return null;
    }

    /**
     * Menghapus berkas KYC lama pada disk aktif (Supabase S3 / public) berdasarkan URL publik atau path relatif.
     */
    private function deleteOldKycFile(?string $fileUrl): void
    {
        if (empty($fileUrl)) {
            return;
        }

        $diskName = (string) config('filesystems.default', 'public');
        $disk     = Storage::disk($diskName);

        $urlPath         = (string) parse_url($fileUrl, PHP_URL_PATH);
        $bucket          = (string) config("filesystems.disks.{$diskName}.bucket", '');
        $bucketPrefix    = $bucket !== '' ? '/storage/v1/object/public/' . $bucket . '/' : '';
        $oldRelativePath = ($bucketPrefix !== '' && str_starts_with($urlPath, $bucketPrefix))
            ? substr($urlPath, strlen($bucketPrefix))
            : ltrim(str_replace('/storage/', '', $urlPath), '/');

        if ($oldRelativePath !== '' && $disk->exists($oldRelativePath)) {
            $disk->delete($oldRelativePath);
        }
    }
}