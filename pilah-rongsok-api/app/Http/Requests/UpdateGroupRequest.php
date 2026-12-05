<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateGroupRequest extends FormRequest
{
    /**
     * Panggil GroupPolicy::update(). Jika false, Laravel otomatis melempar 403 Forbidden.
     */
    public function authorize(): bool
    {
        $group = $this->route('group');

        return $this->user()->can('update', $group);
    }

    /**
     * Aturan validasi field grup (sesuaikan dengan kolom di tabel `groups`).
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'address_notes' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Nama grup wajib diisi.',
            'name.max' => 'Nama grup maksimal 100 karakter.',
        ];
    }
}