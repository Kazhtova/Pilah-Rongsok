<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\AdminAuthController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminManagementController;
use App\Http\Controllers\Auction\AuctionController;
use App\Http\Controllers\Auction\BidController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DeviceTokenController;
use App\Http\Controllers\DuitkuWebhookController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\Order\OrderActionController;
use App\Http\Controllers\Order\OrderController;
use App\Http\Controllers\Order\OrderPoolController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\WalletController;
use App\Http\Controllers\WalletTopupController;

/*
|--------------------------------------------------------------------------
| Public & Webhook Routes
|--------------------------------------------------------------------------
*/

Route::get('/categories', [CategoryController::class, 'getLeafCategories']);

// Webhook Payment Gateway Duitku (Publik, validasi internal via Signature MD5)
Route::post('/webhooks/duitku', [DuitkuWebhookController::class, 'handle'])->middleware('throttle:60,1');

if (app()->environment('local') && config('services.duitku.sandbox')) {
    Route::post('/dev/simulate-duitku-pay', [DuitkuWebhookController::class, 'simulatePayment']);
}

Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('/request-otp', [AuthController::class, 'requestOtp'])->middleware('throttle:5,1');
    Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:10,1');
});

/*
|--------------------------------------------------------------------------
| User C2C Routes (Guard: sanctum -> users)
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:sanctum'])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/auth/reupload-kyc', [AuthController::class, 'reuploadKyc']);
    Route::post('/auth/upgrade-to-mitra', [AuthController::class, 'upgradeToMitra'])->middleware('throttle:5,1');
    Route::post('/upload', [UploadController::class, 'store'])->middleware('throttle:20,1');

    Route::post('/device-tokens', [DeviceTokenController::class, 'store']);
    Route::delete('/device-tokens', [DeviceTokenController::class, 'destroy']);

    // Manajemen Kelompok / Institusi (Khusus Role Warga: Leader & Member)
    Route::prefix('groups')->group(function () {
        Route::get('/', [GroupController::class, 'index']);
        Route::post('/', [GroupController::class, 'store']);
        Route::get('/{groupId}', [GroupController::class, 'show'])->whereNumber('groupId');
        Route::put('/{groupId}', [GroupController::class, 'update'])->whereNumber('groupId');
        Route::patch('/{groupId}', [GroupController::class, 'update'])->whereNumber('groupId');
        Route::get('/{groupId}/search-candidates', [GroupController::class, 'searchCandidateWarga'])->whereNumber('groupId');
        Route::post('/{groupId}/members', [GroupController::class, 'addMember'])->whereNumber('groupId');
        Route::delete('/{groupId}/members/{memberUserId}', [GroupController::class, 'removeMember'])->whereNumber(['groupId', 'memberUserId']);
        Route::post('/{groupId}/leave', [GroupController::class, 'leaveGroup'])->whereNumber('groupId');
        Route::post('/{groupId}/reupload-kyc', [GroupController::class, 'reuploadKyc'])->whereNumber('groupId');
    });

    // Dompet & Top-Up Duitku Payment Gateway
    Route::prefix('wallet')->group(function () {
        Route::get('/balance', [WalletController::class, 'getBalance']);
        Route::get('/history', [WalletController::class, 'getHistory']);

        Route::get('/payment-methods', [WalletTopupController::class, 'paymentMethods']);
        Route::post('/topup', [WalletTopupController::class, 'store']);
        Route::get('/topup-history', [WalletTopupController::class, 'index']);
        Route::get('/topup/{merchantOrderId}', [WalletTopupController::class, 'show']);
    });

    // Rute riwayat tetap bisa diakses meski akun belum diverifikasi Admin
    Route::get('/orders/history', [OrderController::class, 'history']);
    Route::get('/auctions/history', [AuctionController::class, 'history']);

    // SELURUH SKEMA UTAMA (Jual Beli, Hibah, Lelang) WAJIB LOLOS VALIDASI AKUN
    Route::middleware(['kyc.verified'])->group(function () {
        Route::prefix('orders')->group(function () {
            Route::post('/', [OrderController::class, 'store']);
            Route::get('/available', [OrderPoolController::class, 'index']);

            // Detail (untuk form edit), Update, dan Hapus pesanan (selama status masih pending)
            Route::get('/{id}', [OrderController::class, 'show'])->whereNumber('id');
            Route::put('/{id}', [OrderController::class, 'update'])->whereNumber('id');
            Route::patch('/{id}', [OrderController::class, 'update'])->whereNumber('id');
            Route::delete('/{id}', [OrderController::class, 'destroy'])->whereNumber('id');

            // Alur Aksi & Transaksi Pesanan
            Route::post('/{id}/accept', [OrderPoolController::class, 'accept'])->whereNumber('id');
            Route::post('/{id}/weigh', [OrderActionController::class, 'inputWeight'])->whereNumber('id');
            Route::post('/{id}/approve', [OrderActionController::class, 'approveAndSettle'])->whereNumber('id');
            Route::post('/{id}/objection', [OrderActionController::class, 'objection'])->whereNumber('id');
            Route::post('/{id}/cancel-creator', [OrderController::class, 'cancelByCreator'])->whereNumber('id');
            Route::post('/{id}/location', [OrderActionController::class, 'updateLocation'])->whereNumber('id');
            Route::post('/{id}/cancel', [OrderActionController::class, 'cancelOrder'])->whereNumber('id');
        });

        Route::prefix('auctions')->group(function () {
            Route::post('/', [AuctionController::class, 'store']);
            Route::get('/available', [AuctionController::class, 'availableAuctions']);

            // Detail (form edit), Update, Hapus (bids_count === 0), dan Batal Resmi (bids_count > 0)
            Route::get('/{id}', [AuctionController::class, 'show'])->whereNumber('id');
            Route::put('/{id}', [AuctionController::class, 'update'])->whereNumber('id');
            Route::patch('/{id}', [AuctionController::class, 'update'])->whereNumber('id');
            Route::delete('/{id}', [AuctionController::class, 'destroy'])->whereNumber('id');
            Route::post('/{id}/cancel', [AuctionController::class, 'cancelAuction'])->whereNumber('id');

            // Penawaran & Penutupan Lelang
            Route::post('/{id}/bid', [BidController::class, 'placeBid'])->whereNumber('id');
            Route::post('/{id}/close', [AuctionController::class, 'closeAuction'])->whereNumber('id');
        });
    });
});

/*
|--------------------------------------------------------------------------
| Admin Routes (Guard: admin -> admins)
|--------------------------------------------------------------------------
*/

Route::prefix('admin')->group(function () {
    // Login Admin (Publik dengan Rate Limiting)
    Route::post('/auth/login', [AdminAuthController::class, 'login'])->middleware('throttle:5,1');

    // Terproteksi Guard Admin & Wajib is_active = true
    Route::middleware(['auth:admin', 'admin.role'])->group(function () {
        Route::get('/auth/me', [AdminAuthController::class, 'me']);
        Route::post('/auth/logout', [AdminAuthController::class, 'logout']);

        // Operasional Harian (Bisa diakses super_admin maupun operator)
        Route::get('/users', [AdminController::class, 'indexUsers']);
        Route::get('/users/{id}', [AdminController::class, 'showUser'])->whereNumber('id');
        Route::post('/assisted-register', [AdminController::class, 'assistedRegister']);
        Route::post('/users/{id}/verify', [AdminController::class, 'verifyUser'])->whereNumber('id');

        // Aksi Finansial, Audit & Manajemen Admin (Khusus super_admin)
        Route::middleware(['admin.role:super_admin'])->group(function () {
            Route::post('/topup', [AdminController::class, 'topup']);
            Route::get('/audit-logs', [AdminController::class, 'auditLogs']);

            Route::get('/admins', [AdminManagementController::class, 'index']);
            Route::post('/admins', [AdminManagementController::class, 'store']);
            Route::patch('/admins/{id}/status', [AdminManagementController::class, 'updateStatus'])->whereNumber('id');
        });
    });
});