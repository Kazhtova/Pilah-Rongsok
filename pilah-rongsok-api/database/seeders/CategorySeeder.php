<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Category;

class CategorySeeder extends Seeder
{
    public function run()
    {
        // 1. Kategori Induk (Plastik)
        $plastik = Category::create(['name' => 'Plastik']);
        // Kategori Daun (Bisa dipilih saat buat pesanan)
        Category::create(['parent_id' => $plastik->id, 'name' => 'Botol PET Bersih', 'price_per_kg' => 3000]);
        Category::create(['parent_id' => $plastik->id, 'name' => 'Plastik Campur', 'price_per_kg' => 1500]);

        // 2. Kategori Induk (Logam)
        $logam = Category::create(['name' => 'Logam & Besi']);
        Category::create(['parent_id' => $logam->id, 'name' => 'Besi Padat', 'price_per_kg' => 4500]);
        Category::create(['parent_id' => $logam->id, 'name' => 'Aluminium', 'price_per_kg' => 12000]);
        
        // 3. Kategori Induk (Kertas)
        $kertas = Category::create(['name' => 'Kertas & Kardus']);
        Category::create(['parent_id' => $kertas->id, 'name' => 'Kardus Bekas', 'price_per_kg' => 2000]);
    }
}