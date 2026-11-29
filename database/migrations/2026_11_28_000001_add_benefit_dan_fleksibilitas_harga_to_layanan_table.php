<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Katalog Tahap 3: benefit layanan dan fleksibilitas harga.
 *
 *  - benefit       : daftar poin fasilitas yang termasuk dalam layanan (JSON array of string), null = belum diisi
 *  - tipe_harga    : 'tetap' (harga pasti) atau 'mulai_dari' (starting price, bisa naik sesuai kebutuhan)
 *  - catatan_harga : keterangan fleksibilitas, mis. "Bisa disesuaikan jumlah tamu & menu"
 *
 * Kolom `harga` (angka dasar) dan `satuan` TIDAK diubah, sehingga perhitungan pada PemesananController dan Invoice
 * tetap memakai angka yang sama. Semua kolom baru nullable/berdefault agar layanan lama tetap valid
 * (layanan lama otomatis bertipe harga 'tetap' tanpa benefit).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('layanan', function (Blueprint $t) {
            $t->json('benefit')->nullable()->after('deskripsi');
            $t->string('tipe_harga', 20)->default('tetap')->after('satuan');
            $t->string('catatan_harga', 255)->nullable()->after('tipe_harga');
        });
    }

    public function down(): void
    {
        Schema::table('layanan', function (Blueprint $t) {
            $t->dropColumn(['benefit', 'tipe_harga', 'catatan_harga']);
        });
    }
};
