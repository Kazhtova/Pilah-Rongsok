<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class AdminAuditService
{
    public function log(
        Request $request,
        string $action,
        ?Model $subject = null,
        ?array $before = null,
        ?array $after = null,
        ?Admin $admin = null
    ): AdminAuditLog {
        $actor = $admin ?? $request->user('admin');

        return AdminAuditLog::create([
            'admin_id'     => $actor?->id,
            'action'       => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id'   => $subject?->getKey(),
            'before'       => $before,
            'after'        => $after,
            'ip_address'   => $request->ip(),
            'created_at'   => now(),
        ]);
    }
}