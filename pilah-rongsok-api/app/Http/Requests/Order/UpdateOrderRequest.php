<?php

namespace App\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

class UpdateOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category_id'      => ['sometimes', 'required', 'integer', 'exists:categories,id'],
            'estimated_weight' => ['sometimes', 'required', 'numeric', 'min:1'],
            'photo_url'        => ['sometimes', 'required', 'string', 'max:500'],
            'latitude'         => ['sometimes', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude'        => ['sometimes', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'address_notes'    => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'category_id.exists'      => 'Kategori sampah yang dipilih tidak valid.',
            'estimated_weight.min'    => 'Berat estimasi minimal adalah 1 kg.',
            'latitude.required_with'  => 'Latitude wajib diisi apabila longitude diperbarui.',
            'longitude.required_with' => 'Longitude wajib diisi apabila latitude diperbarui.',
        ];
    }
}