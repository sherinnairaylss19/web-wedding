<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengajuan reschedule dari PELANGGAN (tahap 5C).
 *
 * Tabel ini terpisah dari riwayat_reschedule: riwayat_reschedule mencatat perubahan tanggal yang SUDAH diterapkan admin
 * (admin_id wajib), sedangkan pengajuan_reschedule mencatat PERMINTAAN pelanggan yang belum tentu disetujui. Mengajukan
 * tidak mengubah pemesanan.tanggal_acara dan tidak menempati kuota tanggal baru; tanggal acara baru berubah hanya bila
 * admin memprosesnya (alur admin bukan bagian tahap ini). Tabel baru, jadi data lama tidak terpengaruh.
 *
 *  - tanggal_lama   : tanggal acara saat pengajuan dibuat (dibekukan, tetap benar walau tanggal acara kemudian berubah)
 *  - tanggal_baru   : tanggal yang diminta
 *  - status         : Menunggu | Disetujui | Ditolak
 *  - catatan_admin, diproses_oleh, diproses_pada: diisi saat admin memproses (NULL selama Menunggu)
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('pengajuan_reschedule', function (Blueprint $t) {
            $t->id();
            $t->foreignId('pemesanan_id')->constrained('pemesanan')->restrictOnDelete();
            $t->foreignId('pelanggan_id')->nullable()->constrained('pelanggans')->nullOnDelete();
            $t->date('tanggal_lama');
            $t->date('tanggal_baru');
            $t->string('alasan', 500);
            $t->string('status', 12)->default('Menunggu');
            $t->string('catatan_admin')->nullable();
            $t->foreignId('diproses_oleh')->nullable()->constrained('admin')->nullOnDelete();
            $t->timestamp('diproses_pada')->nullable();
            $t->timestamps();

            $t->index(['pemesanan_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pengajuan_reschedule');
    }
};
