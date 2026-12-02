<?php

namespace Database\Seeders;

use App\Models\Layanan;
use Illuminate\Database\Seeder;

/** Data contoh (dummy) isi paket. Ganti dengan data asli dari pemilik Ike's Gallery. */
class BenefitLayananSeeder extends Seeder
{
    public function run(): void
    {
        $data = [
            'Tumpeng & Snack Box' => [
                'Risol isi ragout ayam', 'Lontong isi sayuran', 'Kue air', 'Dadar gulung',
                'Air mineral gelas', 'Kemasan box karton',
            ],
            'Nasi Box Premium' => [
                'Nasi putih', 'Ayam bakar atau daging empal (pilih salah satu)', 'Tempe orek', 'Telur balado',
                'Sambal terasi dan lalapan', 'Buah segar potong', 'Air mineral',
            ],
            'Prasmanan Reguler' => [
                'Nasi putih', 'Ayam goreng kremes', 'Sapi lada hitam', 'Capcay sayur', 'Tempe orek',
                'Sambal dan lalapan', 'Kerupuk', 'Buah potong', 'Perlengkapan prasmanan (chafing dish)',
                'Minimal pemesanan 100 porsi',
            ],
            'Prasmanan Gold' => [
                'Menu utama premium (nasi, ayam, daging, seafood, sayur)', 'Live station sate dan pasta',
                'Dessert: puding dan es buah', 'Pelayan berseragam (1 pelayan per 50 tamu)',
                'Piring keramik dan alat makan lengkap', 'Dekorasi meja prasmanan',
            ],
            'Akad Intimate' => [
                'Dekorasi akad minimalis', 'Rias pengantin untuk akad', 'Busana akad pengantin',
                'Meja akad dan kursi keluarga inti', 'Dokumentasi foto akad', 'Untuk keluarga inti (maksimal 30 orang)',
            ],
            'Wedding Rias + Dekor' => [
                'Rias pengantin akad dan resepsi', 'Busana pengantin akad dan resepsi', 'Dekorasi pelaminan elegan',
                'Bunga tangan pengantin', 'Rias untuk 2 orang tua pengantin',
            ],
            'Wedding Lengkap' => [
                'Rias pengantin akad dan resepsi', 'Busana pengantin akad dan resepsi', 'Dekorasi pelaminan dan panggung',
                'Katering prasmanan 300 porsi', 'MC acara', 'Dokumentasi foto dan video', 'Sound system dasar',
            ],
            'Wedding Premium Gedung' => [
                'Sewa gedung (kapasitas hingga 500 tamu, 5 jam)', 'Rias dan busana pengantin akad dan resepsi',
                'Dekorasi gedung dan pelaminan mewah', 'Katering prasmanan Gold 500 porsi',
                'MC dan entertainment (band atau organ tunggal)', 'Dokumentasi foto dan video',
                'Koordinator acara (wedding organizer)',
            ],
        ];

        foreach ($data as $nama => $benefit) {
            $layanan = Layanan::where('nama', $nama)->first();
            if ($layanan) {
                $layanan->update(['benefit' => Layanan::bersihkanBenefit($benefit)]);
            }
        }
    }
}