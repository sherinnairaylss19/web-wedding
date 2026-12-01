<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jejak pembatalan pesanan (tahap 5C-Client: pembatalan mandiri oleh pelanggan).
 *
 *  - alasan_batal     : alasan yang ditulis pelanggan (NULL bila dibatalkan admin lewat panel, atau data lama)
 *  - dibatalkan_pada  : waktu pembatalan mandiri, disimpan UTC seperti timestamp lain dan ditampilkan dalam WIB
 *  - dibatalkan_oleh  : 'pelanggan' untuk pembatalan mandiri; NULL untuk pembatalan lewat admin dan data lama
 *
 * Kolom nullable, jadi pesanan Dibatalkan yang sudah ada tidak berubah. Kuota tanggal tidak butuh kolom: pesanan
 * berstatus Dibatalkan otomatis tidak lagi menempati kuota (Pemesanan::scopeMenempatiKuota). dana_batal sengaja
 * tidak diisi oleh pembatalan mandiri: perlakuan dana (hangus / dikeluarkan) tetap keputusan admin.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('pemesanan', function (Blueprint $t) {
            $t->string('alasan_batal', 500)->nullable()->after('dana_batal');
            $t->timestamp('dibatalkan_pada')->nullable()->after('alasan_batal');
            $t->string('dibatalkan_oleh', 12)->nullable()->after('dibatalkan_pada');
        });
    }

    public function down(): void
    {
        Schema::table('pemesanan', function (Blueprint $t) {
            $t->dropColumn(['alasan_batal', 'dibatalkan_pada', 'dibatalkan_oleh']);
        });
    }
};
