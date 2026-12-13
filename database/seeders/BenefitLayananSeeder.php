<?php

namespace Database\Seeders;

use App\Models\Layanan;
use Illuminate\Database\Seeder;

/**
 * Isi paket beserta ESTIMASI nilai tiap poin (rupiah). Catering dihitung per porsi/box, Wedding nominal tetap.
 * Harga ini perkiraan pasar, bukan daftar harga resmi Ike's Gallery: sesuaikan lewat menu admin Layanan.
 * null = ketentuan paket (bukan barang/jasa), jadi tidak bernominal.
 *
 * Aman dijalankan ulang: daftar poin dan harga yang sudah diisi admin tidak ditimpa; hanya poin yang belum
 * berharga yang dilengkapi. php artisan db:seed --class=BenefitLayananSeeder
 */
class BenefitLayananSeeder extends Seeder
{
    public const DATA = [
        'Tumpeng & Snack Box' => [
            'Risol isi ragout ayam' => 6000, 'Lontong isi sayuran' => 5000, 'Kue air' => 4000, 'Dadar gulung' => 4000,
            'Air mineral gelas' => 1000, 'Kemasan box karton' => 2500,
        ],
        'Nasi Box Premium' => [
            'Nasi putih' => 5000, 'Ayam bakar atau daging empal (pilih salah satu)' => 15000, 'Tempe orek' => 4000,
            'Telur balado' => 5000, 'Sambal terasi dan lalapan' => 2000, 'Buah segar potong' => 4000, 'Air mineral' => 2000,
        ],
        'Prasmanan Reguler' => [
            'Nasi putih' => 6000, 'Ayam goreng kremes' => 14000, 'Sapi lada hitam' => 18000, 'Capcay sayur' => 7000,
            'Tempe orek' => 4000, 'Sambal dan lalapan' => 3000, 'Kerupuk' => 2000, 'Buah potong' => 6000,
            'Perlengkapan prasmanan (chafing dish)' => 5000, 'Minimal pemesanan 100 porsi' => null,
        ],
        'Prasmanan Gold' => [
            'Menu utama premium (nasi, ayam, daging, seafood, sayur)' => 60000, 'Live station sate dan pasta' => 25000,
            'Dessert: puding dan es buah' => 10000, 'Pelayan berseragam (1 pelayan per 50 tamu)' => 5000,
            'Piring keramik dan alat makan lengkap' => 5000, 'Dekorasi meja prasmanan' => 3000,
        ],
        'Akad Intimate' => [
            'Dekorasi akad minimalis' => 2500000, 'Rias pengantin untuk akad' => 1500000, 'Busana akad pengantin' => 1000000,
            'Meja akad dan kursi keluarga inti' => 500000, 'Dokumentasi foto akad' => 1200000,
            'Untuk keluarga inti (maksimal 30 orang)' => null,
        ],
        'Wedding Rias + Dekor' => [
            'Rias pengantin akad dan resepsi' => 3000000, 'Busana pengantin akad dan resepsi' => 2500000,
            'Dekorasi pelaminan elegan' => 4500000, 'Bunga tangan pengantin' => 250000,
            'Rias untuk 2 orang tua pengantin' => 600000,
        ],
        'Wedding Lengkap' => [
            'Rias pengantin akad dan resepsi' => 3000000, 'Busana pengantin akad dan resepsi' => 2500000,
            'Dekorasi pelaminan dan panggung' => 6000000, 'Katering prasmanan 300 porsi' => 15000000,
            'MC acara' => 1500000, 'Dokumentasi foto dan video' => 3000000, 'Sound system dasar' => 1000000,
        ],
        'Wedding Premium Gedung' => [
            'Sewa gedung (kapasitas hingga 500 tamu, 5 jam)' => 8000000,
            'Rias dan busana pengantin akad dan resepsi' => 5000000, 'Dekorasi gedung dan pelaminan mewah' => 9000000,
            'Katering prasmanan Gold 500 porsi' => 30000000, 'MC dan entertainment (band atau organ tunggal)' => 3500000,
            'Dokumentasi foto dan video' => 3500000, 'Koordinator acara (wedding organizer)' => 2000000,
        ],
    ];

    public function run(): void
    {
        foreach (self::DATA as $nama => $referensi) {
            $layanan = Layanan::where('nama', $nama)->first();
            if (! $layanan) continue;

            $harga = [];
            foreach ($referensi as $poin => $nilai) $harga[mb_strtolower($poin)] = $nilai;

            // Poin yang sudah ada di database dipertahankan apa adanya; daftar contoh hanya dipakai bila masih kosong.
            $items = $layanan->item_benefit
                ?: array_map(fn ($poin) => ['nama' => $poin], array_keys($referensi));
            $items = array_map(function ($i) use ($harga) {
                $i['harga'] = $i['harga'] ?? $harga[mb_strtolower($i['nama'])] ?? null;

                return $i;
            }, $items);

            $benefit = Layanan::susunBenefit($items, $layanan->kategori);
            // Aturan yang sama dengan form admin: total nilai poin harus di bawah harga jual.
            $total = collect($benefit)->sum(fn ($i) => is_array($i) ? $i['harga'] : 0);
            if ($total >= (int) $layanan->harga) {
                $this->command?->warn("Dilewati: harga poin \"{$nama}\" ({$total}) tidak di bawah harga jual ({$layanan->harga}).");
                continue;
            }

            $layanan->update(['benefit' => $benefit]);
        }
    }
}
