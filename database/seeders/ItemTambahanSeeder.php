<?php

namespace Database\Seeders;

use App\Models\ItemTambahan;
use Illuminate\Database\Seeder;

/**
 * DATA CONTOH (dummy) untuk uji coba. Harganya BUKAN harga Ike's Gallery, jadi sengaja tidak dipanggil DatabaseSeeder.
 * Jalankan manual bila perlu: php artisan db:seed --class=ItemTambahanSeeder
 */
class ItemTambahanSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['Es buah', 7000, ItemTambahan::SATUAN_PER_PORSI, 'Catering'],
            ['Puding', 5000, ItemTambahan::SATUAN_PER_PORSI, 'Catering'],
            ['Live station sate', 2500000, ItemTambahan::SATUAN_TETAP, null],
            ['Photobooth', 1500000, ItemTambahan::SATUAN_TETAP, 'Wedding'],
        ] as [$nama, $harga, $satuan, $kategori]) {
            ItemTambahan::firstOrCreate(['nama' => $nama], compact('harga', 'satuan', 'kategori'));
        }
    }
}
