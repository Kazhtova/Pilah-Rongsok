<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    public function handle(Request $request, Closure $next, string $role): Response
    {
        // Pastikan user sudah login
        if (!$request->user()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // Cek apakah role user sesuai dengan parameter middleware
        if ($request->user()->role->value !== $role) {
            return response()->json([
                'message' => 'Akses ditolak. Endpoint ini khusus untuk peran: ' . $role
            ], 403);
        }

        return $next($request);
    }
}