<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureAdminRole
{
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        $admin = $request->user('admin');

        if (!$admin) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (!$admin->is_active) {
            return response()->json([
                'message' => 'Akun Admin Anda sedang dinonaktifkan.',
            ], 403);
        }

        if (!empty($roles)) {
            $currentRole = $admin->admin_role instanceof \BackedEnum
                ? $admin->admin_role->value
                : (string) $admin->admin_role;

            if (!in_array($currentRole, $roles, true)) {
                return response()->json([
                    'message' => 'Akses ditolak. Anda tidak memiliki hak akses (' . implode(', ', $roles) . ') untuk tindakan ini.',
                ], 403);
            }
        }

        return $next($request);
    }
}