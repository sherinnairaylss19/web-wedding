<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenggat soft-lock slot tanggal (tahap 5B-Client).
 *
 *  - soft_lock_sampai : batas waktu pelanggan mengirim bukti pembayaran DP pertama (disimpan UTC seperti timestamp lain,
 *                       ditampilkan dalam WIB). Diisi saat pesanan dibuat: waktu sekarang + ikes.pemesanan.soft_lock_jam.
 *                       NULL = tanpa soft-lock (pesanan lama, atau soft_lock_jam = 0), jadi tidak pernah dilepas otomatis.
 *
 * Kolom nullable: pesanan yang sudah ada tidak berubah perilakunya. Indeks mempercepat pencarian pesanan kedaluwarsa
 * oleh perintah pemesanan:lepas-kedaluwarsa dan pengecekan kuota.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('pemesanan', function (Blueprint $t) {
            $t->timestamp('soft_lock_sampai')->nullable()->after('dibatalkan_oleh');
            $t->index('soft_lock_sampai');
        });
    }

    public function down(): void
    {
        Schema::table('pemesanan', function (Blueprint $t) {
            $t->dropIndex(['soft_lock_sampai']);
            $t->dropColumn('soft_lock_sampai');
        });
    }
};
