<?php

namespace App\Http\Controllers;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\AdminAuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Password;

class AdminManagementController extends Controller
{
    private const SUPER_ADMIN_EMAIL = 'admin@pilahrongsok.my.id';
    private const OPERATOR_EMAIL    = 'support@pilahrongsok.my.id';

    /**
     * GET /api/admin/admins
     * Daftar seluruh akun internal admin/operator.
     */
    public function index(Request $request)
    {
        $admins = Admin::query()
            ->when($request->admin_role, fn ($q, $role) => $q->where('admin_role', $role))
            ->when(isset($request->is_active), fn ($q) => $q->where('is_active', filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN)))
            ->latest('created_at')
            ->paginate(20);

        return response()->json([
            'message' => 'Berhasil mengambil daftar akun admin.',
            'data'    => $admins,
        ]);
    }

    /**
     * POST /api/admin/admins
     * - Super Admin hanya boleh ada 1 akun (admin@pilahrongsok.my.id).
     * - Operator boleh dibuat tanpa batas dengan nama unik dan wajib menggunakan email support@pilahrongsok.my.id.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'       => 'required|string|max:255|unique:admins,name',
            'email'      => 'nullable|email',
            'password'   => ['required', 'string', Password::min(8)],
            'admin_role' => ['required', new Enum(AdminRole::class)],
            'is_active'  => 'nullable|boolean',
        ], [
            'name.unique' => 'Nama admin/operator sudah digunakan. Gunakan nama yang unik.',
        ]);

        $roleValue = $validated['admin_role'] instanceof \BackedEnum
            ? $validated['admin_role']->value
            : (string) $validated['admin_role'];

        // 1. Aturan Super Admin Tunggal
        if ($roleValue === AdminRole::SUPER_ADMIN->value) {
            $superAdminExists = Admin::where('admin_role', AdminRole::SUPER_ADMIN->value)->exists();

            if ($superAdminExists) {
                return response()->json([
                    'message' => 'Akun Super Admin hanya diperbolehkan satu dan sudah terdaftar di sistem.',
                ], 422);
            }

            $assignedEmail = self::SUPER_ADMIN_EMAIL;
        } else {
            // 2. Aturan Operator: wajib menggunakan support@pilahrongsok.my.id
            if (!empty($validated['email']) && strtolower($validated['email']) !== self::OPERATOR_EMAIL) {
                return response()->json([
                    'message' => 'Akun Operator wajib menggunakan alamat email ' . self::OPERATOR_EMAIL . '.',
                    'errors'  => [
                        'email' => ['Akun Operator wajib menggunakan alamat email ' . self::OPERATOR_EMAIL . '.'],
                    ],
                ], 422);
            }

            $assignedEmail = self::OPERATOR_EMAIL;
        }

        $newAdmin = DB::transaction(function () use ($request, $validated, $roleValue, $assignedEmail) {
            if ($roleValue === AdminRole::SUPER_ADMIN->value) {
                // Kunci baris untuk mencegah race condition pembuatan super admin ganda
                if (Admin::where('admin_role', AdminRole::SUPER_ADMIN->value)->lockForUpdate()->exists()) {
                    throw new \RuntimeException('Akun Super Admin sudah ada.');
                }
            }

            $created = Admin::create([
                'name'       => trim($validated['name']),
                'email'      => $assignedEmail,
                'password'   => $validated['password'],
                'admin_role' => $roleValue,
                'is_active'  => $validated['is_active'] ?? true,
            ]);

            $actor = $request->user('admin');

            AdminAuditLog::create([
                'admin_id'     => $actor->id,
                'action'       => 'admin.create',
                'subject_type' => $created->getMorphClass(),
                'subject_id'   => $created->id,
                'before'       => null,
                'after'        => [
                    'name'       => $created->name,
                    'email'      => $created->email,
                    'admin_role' => $roleValue,
                    'is_active'  => $created->is_active,
                ],
                'ip_address'   => $request->ip(),
                'created_at'   => now(),
            ]);

            return $created;
        });

        return response()->json([
            'message' => 'Akun admin baru berhasil dibuat.',
            'data'    => $newAdmin,
        ], 201);
    }

    /**
     * PATCH /api/admin/admins/{id}/status
     * Mengaktifkan atau menonaktifkan akun operator/admin lain.
     */
    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'is_active' => 'required|boolean',
        ]);

        $actor       = $request->user('admin');
        $targetAdmin = Admin::findOrFail($id);

        if ($actor->id === $targetAdmin->id) {
            return response()->json([
                'message' => 'Anda tidak dapat menonaktifkan akun Anda sendiri.',
            ], 422);
        }

        $updatedAdmin = DB::transaction(function () use ($request, $actor, $id, $validated) {
            $admin = Admin::lockForUpdate()->findOrFail($id);

            $beforeState = [
                'is_active' => $admin->is_active,
            ];

            $admin->is_active = $validated['is_active'];
            $admin->save();

            if (!$admin->is_active) {
                $admin->tokens()->delete();
            }

            AdminAuditLog::create([
                'admin_id'     => $actor->id,
                'action'       => $admin->is_active ? 'admin.activate' : 'admin.deactivate',
                'subject_type' => $admin->getMorphClass(),
                'subject_id'   => $admin->id,
                'before'       => $beforeState,
                'after'        => ['is_active' => $admin->is_active],
                'ip_address'   => $request->ip(),
                'created_at'   => now(),
            ]);

            return $admin;
        });

        return response()->json([
            'message' => $updatedAdmin->is_active
                ? 'Akun admin berhasil diaktifkan.'
                : 'Akun admin berhasil dinonaktifkan dan seluruh sesinya telah dicabut.',
            'data'    => $updatedAdmin,
        ]);
    }
}