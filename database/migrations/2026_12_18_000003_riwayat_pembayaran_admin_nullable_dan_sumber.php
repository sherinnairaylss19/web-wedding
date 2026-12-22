<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pembayaran yang masuk otomatis dari gateway tidak punya admin pencatat, sehingga riwayat_pembayaran.admin_id harus boleh NULL.
 * Kolom `sumber` menandai asal catatan: 'admin' (semua data lama dan pencatatan lewat panel) atau 'gateway' (notifikasi otomatis).
 *
 * down(): hanya menghapus kolom `sumber`. admin_id sengaja dibiarkan nullable karena mengembalikannya ke NOT NULL akan gagal
 * (atau memaksa menghapus jejak audit) bila sudah ada catatan dari gateway.
 */
return new class extends Migration {
    public function up(): void
    {
        // Dua pernyataan terpisah: mengubah kolom lama dan menambah kolom baru tidak dicampur dalam satu blueprint (aman untuk MySQL dan SQLite tes).
        Schema::table('riwayat_pembayaran', function (Blueprint $t) {
            $t->unsignedBigInteger('admin_id')->nullable()->change();
        });
        Schema::table('riwayat_pembayaran', function (Blueprint $t) {
            $t->string('sumber', 10)->default('admin')->after('aksi');
        });
    }

    public function down(): void
    {
        Schema::table('riwayat_pembayaran', function (Blueprint $t) {
            $t->dropColumn('sumber');
        });
    }
};
