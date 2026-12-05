<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class UploadController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'file'   => 'required|image|mimes:jpeg,png,jpg|max:2048',
            'folder' => 'nullable|in:orders,weighings,proofs,kyc-documents',
        ]);

        $folder = $validated['folder'] ?? 'orders';
        $path   = $request->file('file')->store($folder);

        return response()->json([
            'message' => 'File berhasil diunggah.',
            'data'    => [
                'path' => $path,
                'url'  => Storage::url($path),
            ],
        ], 201);
    }
}