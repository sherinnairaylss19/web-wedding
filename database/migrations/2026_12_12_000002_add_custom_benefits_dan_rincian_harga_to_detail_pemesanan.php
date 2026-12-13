<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Benefit pilihan klien dan rincian harga per baris layanan.
 *
 *  - custom_benefits : daftar benefit versi klien (JSON). null = mengikuti katalog; [] = semua poin dihapus.
 *  - rincian_harga   : potret katalog saat memesan (JSON). null pada pesanan lama.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('detail_pemesanan', function (Blueprint $t) {
            $t->json('custom_benefits')->nullable()->after('custom_request');
            $t->json('rincian_harga')->nullable()->after('custom_benefits');
        });
    }

    public function down(): void
    {
        Schema::table('detail_pemesanan', function (Blueprint $t) {
            $t->dropColumn(['custom_benefits', 'rincian_harga']);
        });
    }
};
