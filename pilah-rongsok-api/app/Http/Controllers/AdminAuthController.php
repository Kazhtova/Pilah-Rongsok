<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AdminAuthController extends Controller
{
    /**
     * POST /api/admin/auth/login
     * Mendukung login via `email` (untuk Super Admin tunggal) maupun `name` unik (untuk Operator).
     */
    public function login(Request $request)
    {
        $validated = $request->validate([
            'identifier' => 'required_without_all:email,name|string',
            'email'      => 'required_without_all:identifier,name|string',
            'name'       => 'nullable|string',
            'password'   => 'required|string',
        ]);

        $loginKey = trim((string) ($validated['identifier'] ?? $validated['name'] ?? $validated['email']));

        // Jika login menggunakan email bersama support@pilahrongsok.my.id tanpa menyebut nama operator
        if (strtolower($loginKey) === 'support@pilahrongsok.my.id' && empty($validated['name'])) {
            return response()->json([
                'message' => 'Untuk akun Operator, silakan login menggunakan Nama Operator unik Anda.',
            ], 422);
        }

        $admin = Admin::where('name', $loginKey)
            ->orWhere(function ($q) use ($loginKey) {
                $q->where('email', $loginKey)
                  ->where('email', '!=', 'support@pilahrongsok.my.id');
            })
            ->first();

        if (!$admin || !Hash::check($validated['password'], $admin->password)) {
            return response()->json([
                'message' => 'Kredensial atau password tidak valid.',
            ], 401);
        }

        if (!$admin->is_active) {
            return response()->json([
                'message' => 'Akun Admin Anda telah dinonaktifkan. Hubungi Super Admin.',
            ], 403);
        }

        $admin->update([
            'last_login_at' => now(),
        ]);

        $roleName = $admin->admin_role instanceof \BackedEnum
            ? $admin->admin_role->value
            : (string) $admin->admin_role;

        $token = $admin->createToken('admin_token_' . $roleName)->plainTextToken;

        return response()->json([
            'message'      => 'Login Admin berhasil.',
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'admin'        => $admin,
        ], 200);
    }

    /**
     * GET /api/admin/auth/me (Wajib auth:admin)
     */
    public function me(Request $request)
    {
        return response()->json([
            'admin' => $request->user('admin'),
        ]);
    }

    /**
     * POST /api/admin/auth/logout (Wajib auth:admin)
     */
    public function logout(Request $request)
    {
        $request->user('admin')->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Berhasil logout dari sesi Admin.',
        ]);
    }
}