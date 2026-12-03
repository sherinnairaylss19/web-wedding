<?php

namespace Database\Seeders;

use App\Models\{Layanan, LayananFoto};
use Illuminate\Database\Seeder;

/** Foto galeri contoh (memakai foto stok yang sama dengan sampul paket sekategori). Ganti dengan foto asli lewat admin. */
class GaleriLayananSeeder extends Seeder
{
    public function run(): void
    {
        $foto = [
            'Wedding' => ['photo-1465495976277-4387d4b0b4c6', 'photo-1519741497674-611481863552', 'photo-1511795409834-ef04bbd61622', 'photo-1464366400600-7168b8af9bc3'],
            'Catering' => ['photo-1504674900247-0877df9cc836', 'photo-1555244162-803834f70033', 'photo-1414235077428-338989a2e8c0', 'photo-1555939594-58d7cb561ad1'],
        ];
        foreach (Layanan::all() as $l) {
            $urutan = 0;
            foreach ($foto[$l->kategori] ?? [] as $path) {
                if ($path === $l->foto) continue;   // sampul sudah tampil di urutan pertama
                LayananFoto::firstOrCreate(['layanan_id' => $l->id, 'path' => $path], ['urutan' => ++$urutan]);
            }
        }
    }
}