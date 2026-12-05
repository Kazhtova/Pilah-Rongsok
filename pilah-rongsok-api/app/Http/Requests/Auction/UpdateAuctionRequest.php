<?php

namespace App\Http\Requests\Auction;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAuctionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category_id'          => ['sometimes', 'required', 'integer', 'exists:categories,id'],
            'estimated_weight'     => ['sometimes', 'required', 'numeric', 'min:5', 'max:10000'],
            'base_price'           => ['sometimes', 'required', 'numeric', 'min:1000'],
            'duration_hours'       => ['sometimes', 'required', 'integer', Rule::in([3, 6, 9, 12])],
            'anti_sniping_enabled' => ['sometimes', 'boolean'],
            'photo_url'            => ['sometimes', 'required', 'string', 'max:500'],
            'latitude'             => ['sometimes', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude'            => ['sometimes', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'address_notes'        => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'category_id.exists'           => 'Kategori sampah yang dipilih tidak valid.',
            'estimated_weight.min'         => 'Berat estimasi minimal untuk lelang adalah 5 kg.',
            'base_price.min'               => 'Harga pembuka lelang minimal adalah Rp 1.000.',
            'duration_hours.in'            => 'Durasi lelang wajib dipilih dari opsi yang tersedia: 3, 6, 9, atau 12 jam.',
            'anti_sniping_enabled.boolean' => 'Nilai pengaturan anti-sniping harus berupa boolean (true/false).',
            'latitude.required_with'       => 'Latitude wajib diisi apabila longitude diperbarui.',
            'longitude.required_with'      => 'Longitude wajib diisi apabila latitude diperbarui.',
        ];
    }
}