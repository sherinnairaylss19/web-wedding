<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Relasi user (pelanggan) ke pemesanan dan testimoni, pilihan metode bayar, dan indeks tanggal acara.
 *
 *  - pemesanan.pelanggan_id        : akun pelanggan yang memesan (NULL untuk pesanan lama / tamu). Dasar aturan
 *                                    "1 user = 1 pemesanan aktif". nullOnDelete: menghapus akun tidak boleh
 *                                    menghapus atau menggagalkan catatan pesanan dan keuangannya.
 *  - pemesanan.metode_bayar_pilihan: 'Virtual Account' atau 'Transfer Manual' (pilihan klien; NULL = belum memilih).
 *  - pemesanan.tanggal_acara index : pengecekan kuota per tanggal dan daftar tanggal penuh tidak scan seluruh tabel.
 *  - testimoni.pelanggan_id        : akun yang menulis testimoni (NULL untuk testimoni lama).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('pemesanan', function (Blueprint $t) {
            $t->foreignId('pelanggan_id')->nullable()->after('klien_id')->constrained('pelanggans')->nullOnDelete();
            $t->string('metode_bayar_pilihan', 20)->nullable()->after('status_pembayaran');
            $t->index('tanggal_acara');
        });

        Schema::table('testimoni', function (Blueprint $t) {
            $t->foreignId('pelanggan_id')->nullable()->after('pemesanan_id')->constrained('pelanggans')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('testimoni', function (Blueprint $t) {
            $t->dropConstrainedForeignId('pelanggan_id');
        });

        // Dipisah satu per satu agar aman juga di SQLite.
        Schema::table('pemesanan', function (Blueprint $t) {
            $t->dropIndex(['tanggal_acara']);
        });
        Schema::table('pemesanan', function (Blueprint $t) {
            $t->dropConstrainedForeignId('pelanggan_id');
        });
        Schema::table('pemesanan', function (Blueprint $t) {
            $t->dropColumn('metode_bayar_pilihan');
        });
    }
};
