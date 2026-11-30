<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Checklist kesiapan acara / lini masa status pesanan (tahap 5F-1, sisi pelanggan).
 *
 * Satu baris = satu tahapan persiapan acara milik satu pesanan. Tahapan awal dibuat otomatis saat pesanan dibuat
 * (App\Services\MilestonePesananService), sesuai kategori layanan (Wedding / Catering). Pengelolaan oleh admin
 * (centang selesai, catatan, ubah urutan) dikerjakan di tahap 5F-2; tahap ini hanya struktur data dan tampilan baca-saja.
 *
 *  - judul        : nama tahapan yang tampil ke pelanggan
 *  - urutan       : posisi tahapan dalam lini masa (1, 2, 3, ...)
 *  - selesai      : sudah selesai atau belum (bawaan: belum)
 *  - catatan      : keterangan singkat untuk pelanggan (opsional)
 *  - selesai_pada : kapan tahapan ditandai selesai (NULL selama belum selesai)
 *
 * Tabel baru, jadi data lama tidak berubah. Pesanan lama yang belum punya baris ditangani service saat halaman status dibuka.
 * Tahapan ikut terhapus bila pesanannya dihapus permanen; pesanan sendiri hanya dihapus lunak sehingga lini masanya tetap ada.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('milestone_pesanan', function (Blueprint $t) {
            $t->id();
            $t->foreignId('pemesanan_id')->constrained('pemesanan')->cascadeOnDelete();
            $t->string('judul', 150);
            $t->unsignedSmallInteger('urutan');
            $t->boolean('selesai')->default(false);
            $t->string('catatan', 500)->nullable();
            $t->timestamp('selesai_pada')->nullable();
            $t->timestamps();

            $t->index(['pemesanan_id', 'urutan']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('milestone_pesanan');
    }
};
