<?php

namespace App\Http\Middleware;

use App\Enums\KycStatus;
use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;

class EnsureAccountEligible
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        // 1. Pengecekan khusus Role Warga: wajib is_verified = true
        if ($user->role === UserRole::WARGA && !$user->is_verified) {
            return response()->json([
                'message' => 'Akun Warga Anda belum diverifikasi. Anda belum dapat melakukan transaksi.',
            ], 403);
        }

        // 2. Pengecekan khusus Role Mitra: wajib dokumen KYC + kyc_status = approved + is_verified = true
        if ($user->role === UserRole::MITRA) {
            if (empty($user->kyc_document_url)) {
                return response()->json([
                    'message' => 'Dokumen KYC belum diunggah. Anda belum dapat mengakses fitur transaksi.',
                ], 403);
            }

            if ($user->kyc_status !== KycStatus::APPROVED || !$user->is_verified) {
                return response()->json([
                    'message' => 'Dokumen KYC dan akun Mitra Anda sedang menunggu persetujuan Admin.',
                ], 403);
            }
        }

        return $next($request);
    }
}