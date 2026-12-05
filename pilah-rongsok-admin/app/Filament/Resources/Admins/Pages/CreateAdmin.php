<?php

namespace App\Filament\Resources\Admins\Pages;

use App\Enums\AdminRole;
use App\Filament\Resources\Admins\AdminResource;
use App\Models\Admin;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateAdmin extends CreateRecord
{
    protected static string $resource = AdminResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $role = $data['admin_role'] instanceof \BackedEnum
            ? $data['admin_role']->value
            : (string) ($data['admin_role'] ?? '');

        if ($role === AdminRole::SUPER_ADMIN->value) {
            if (Admin::where('admin_role', AdminRole::SUPER_ADMIN->value)->exists()) {
                throw ValidationException::withMessages([
                    'admin_role' => 'Akun Super Admin hanya boleh satu dan sudah terdaftar.',
                ]);
            }

            $data['email'] = 'admin@pilahrongsok.my.id';
        } else {
            $data['email'] = 'support@pilahrongsok.my.id';
        }

        $data['name'] = trim((string) $data['name']);

        return $data;
    }
}