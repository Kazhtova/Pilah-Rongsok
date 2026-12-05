<?php

namespace App\Http\Controllers;

use App\Models\Category;
use Illuminate\Http\Request;

class CategoryController extends Controller
{

    public function index()
        {
            $categories = Category::all();
    
            return response()->json([
                'message' => 'Berhasil mengambil data kategori.',
                'data'    => $categories
            ], 200);
        }
    
    public function getLeafCategories()
    {
        // Mengambil kategori turunan (daun) yang aktif dan harganya > 0[cite: 45]
        $categories = Category::whereNotNull('parent_id')
            ->where('is_active', true)
            ->where('price_per_kg', '>', 0)
            ->get();

        return response()->json([
            'message' => 'Berhasil mengambil katalog kategori',
            'data' => $categories
        ]);
    }
}