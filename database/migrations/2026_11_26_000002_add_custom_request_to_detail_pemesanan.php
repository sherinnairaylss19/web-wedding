<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Custom request per layanan.
 *
 * Permintaan khusus klien sekarang melekat pada baris layanan yang dipesan (detail_pemesanan.custom_request),
 * bukan lagi catatan umum di pemesanan.
 *
 * pemesanan.catatan SENGAJA tidak dihapus: pesanan lama masih menyimpan isinya dan tampilan admin/klien masih
 * membacanya. Form pemesanan baru tidak lagi menulis kolom itu (lihat StorePemesananRequest). Kolomnya bisa di-drop
 * di migration terpisah setelah data lamanya diputuskan nasibnya.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('detail_pemesanan', function (Blueprint $t) {
            $t->text('custom_request')->nullable()->after('subtotal');
        });
    }

    public function down(): void
    {
        Schema::table('detail_pemesanan', function (Blueprint $t) {
            $t->dropColumn('custom_request');
        });
    }
};
