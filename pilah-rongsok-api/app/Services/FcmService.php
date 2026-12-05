<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserDeviceToken;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;

class FcmService
{
    public function __construct(protected Messaging $messaging)
    {
    }

    /**
     * Kirim push notification ke seluruh perangkat aktif milik User.
     *
     * @param  array<string, string>  $data
     */
    public function sendToUser(User $user, string $title, string $body, array $data = []): void
    {
        $tokens = $user->deviceTokens()->pluck('fcm_token')->all();

        if (empty($tokens)) {
            return;
        }

        // Pastikan semua value pada payload data bertipe string (syarat wajib FCM HTTP v1)
        $stringData = array_map(fn ($value) => (string) $value, $data);

        $message = CloudMessage::new()
            ->withNotification(Notification::create($title, $body))
            ->withData($stringData);

        try {
            $report = $this->messaging->sendMulticast($message, $tokens);

            // Hapus otomatis token yang tidak valid atau aplikasi sudah di-uninstall
            $invalidTokens = array_merge(
                $report->unknownTokens(),
                $report->invalidTokens()
            );

            if (!empty($invalidTokens)) {
                UserDeviceToken::whereIn('fcm_token', $invalidTokens)->delete();
            }
        } catch (\Throwable $e) {
            Log::error('Gagal mengirim notifikasi FCM', [
                'user_id' => $user->id,
                'error'   => $e->getMessage(),
            ]);
        }
    }
}