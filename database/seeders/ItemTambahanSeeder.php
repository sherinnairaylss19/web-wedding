<?php

namespace Database\Seeders;

use App\Models\ItemTambahan;
use Illuminate\Database\Seeder;

/**
 * Katalog add-on awal dengan ESTIMASI harga pasar, bukan daftar harga resmi Ike's Gallery: sesuaikan lewat menu
 * admin Item Tambahan. firstOrCreate: item yang sudah ada (termasuk harga hasil ubahan admin) tidak ditimpa.
 *
 * Gubukan dijual per paket 100 porsi (nominal tetap) karena porsinya biasanya lebih sedikit dari jumlah tamu;
 * item per porsi selalu dikali seluruh porsi pesanan dan hanya untuk Catering.
 * php artisan db:seed --class=ItemTambahanSeeder
 */
class ItemTambahanSeeder extends Seeder
{
    public function run(): void
    {
        $porsi = ItemTambahan::SATUAN_PER_PORSI;
        $tetap = ItemTambahan::SATUAN_TETAP;

        // [nama, harga, satuan, kategori (null = Catering & Wedding)]
        $data = [
            // Menu tambahan per porsi/box
            ['Es buah', 7000, $porsi, 'Catering'],
            ['Puding', 5000, $porsi, 'Catering'],
            ['Buah potong tambahan', 6000, $porsi, 'Catering'],
            ['Sup ayam jamur', 7000, $porsi, 'Catering'],
            ['Ayam bakar tambahan', 14000, $porsi, 'Catering'],
            ['Rendang daging sapi', 18000, $porsi, 'Catering'],
            ['Ikan asam manis', 12000, $porsi, 'Catering'],
            ['Kerupuk udang', 2000, $porsi, 'Catering'],
            ['Es teh manis', 4000, $porsi, 'Catering'],
            ['Air mineral botol 600 ml', 3500, $porsi, 'Catering'],
            // Pondokan / live station
            ['Live station sate', 2500000, $tetap, null],
            ['Gubukan bakso (100 porsi)', 1500000, $tetap, null],
            ['Gubukan siomay (100 porsi)', 1500000, $tetap, null],
            ['Gubukan soto ayam (100 porsi)', 1500000, $tetap, null],
            ['Gubukan empal gentong (100 porsi)', 2000000, $tetap, null],
            ['Gubukan zuppa soup (100 porsi)', 2000000, $tetap, null],
            ['Gubukan dimsum (100 porsi)', 1800000, $tetap, null],
            ['Gubukan es krim (100 porsi)', 1000000, $tetap, null],
            ['Kambing guling (1 ekor)', 3500000, $tetap, null],
            // Dokumentasi
            ['Photobooth', 1500000, $tetap, 'Wedding'],
            ['Drone (liputan udara 3 jam)', 2000000, $tetap, 'Wedding'],
            ['Video sinematik', 2500000, $tetap, 'Wedding'],
            ['Fotografer tambahan', 1500000, $tetap, 'Wedding'],
            ['Album foto cetak eksklusif', 800000, $tetap, 'Wedding'],
            // Acara dan hiburan
            ['MC tambahan (akad atau resepsi)', 1500000, $tetap, 'Wedding'],
            ['Organ tunggal dan penyanyi', 2500000, $tetap, 'Wedding'],
            ['Sound system tambahan 3000 watt', 1500000, $tetap, 'Wedding'],
            ['Wedding organizer hari-H', 2500000, $tetap, 'Wedding'],
            // Dekorasi dan perlengkapan
            ['Mini garden pelaminan', 1500000, $tetap, 'Wedding'],
            ['Gapura bunga pintu masuk', 1000000, $tetap, 'Wedding'],
            ['Photo gallery prewedding', 500000, $tetap, 'Wedding'],
            ['Tenda dekorasi (per 50 m2)', 1500000, $tetap, null],
            ['Kursi tamu dengan sarung (100 pcs)', 800000, $tetap, null],
            ['Genset cadangan', 1500000, $tetap, null],
            // Rias dan busana
            ['Busana orang tua pengantin (2 pasang)', 1000000, $tetap, 'Wedding'],
            ['Rias dan busana pagar ayu (4 orang)', 1200000, $tetap, 'Wedding'],
            ['Rias keluarga tambahan (per orang)', 250000, $tetap, 'Wedding'],
            ['Henna pengantin', 350000, $tetap, 'Wedding'],
        ];

        foreach ($data as $urutan => [$nama, $harga, $satuan, $kategori]) {
            ItemTambahan::firstOrCreate(['nama' => $nama], compact('harga', 'satuan', 'kategori') + ['aktif' => true, 'urutan' => $urutan + 1]);
        }
    }
}
