<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jejak keputusan admin atas transaksi VA berstatus "Perlu Ditinjau" (layar admin Transaksi VA).
 *
 *  - ditinjau_oleh        : id admin yang memutuskan (tanpa foreign key, agar aman ditambahkan pada SQLite dan MySQL);
 *  - ditinjau_pada        : waktu keputusan;
 *  - catatan_keputusan    : catatan admin (wajib saat dana ditandai dikembalikan: referensi pengembalian);
 *  - tanggal_dikembalikan : tanggal dana dikembalikan ke pelanggan (hanya untuk status "Dikembalikan").
 *
 * Status baru "Dikembalikan" (final) hanya mencatat bahwa dana gateway sudah dikembalikan di luar aplikasi. Dana itu tidak pernah masuk
 * tabel `pembayaran`, jadi tidak menyentuh tabel `pengembalian` maupun laporan keuangan. Kolom `status` berupa string biasa,
 * jadi tidak perlu diubah.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('transaksi_pembayaran', function (Blueprint $t) {
            $t->unsignedBigInteger('ditinjau_oleh')->nullable()->after('catatan_tinjau');
            $t->dateTime('ditinjau_pada')->nullable()->after('ditinjau_oleh');
            $t->string('catatan_keputusan')->nullable()->after('ditinjau_pada');
            $t->date('tanggal_dikembalikan')->nullable()->after('catatan_keputusan');
        });
    }

    public function down(): void
    {
        Schema::table('transaksi_pembayaran', function (Blueprint $t) {
            $t->dropColumn(['ditinjau_oleh', 'ditinjau_pada', 'catatan_keputusan', 'tanggal_dikembalikan']);
        });
    }
};
