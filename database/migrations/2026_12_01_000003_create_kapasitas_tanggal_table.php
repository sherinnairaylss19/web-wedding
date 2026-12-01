<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kapasitas khusus per tanggal acara (tahap 5B-Admin).
 *
 * Kapasitas bawaan semua tanggal ada di config ikes.pemesanan.maks_per_tanggal. Tabel ini hanya menyimpan PENGECUALIAN: satu baris
 * per tanggal yang kapasitasnya diatur admin berbeda dari bawaan (lebih besar untuk musim ramai, lebih kecil untuk membatasi beban,
 * atau 0 untuk menutup tanggal bagi pemesanan baru). Tanggal tanpa baris memakai kapasitas bawaan, jadi data yang sudah ada tidak
 * berubah perilakunya. Tabel baru; tidak menyentuh tabel pemesanan.
 *
 *  - tanggal     : tanggal acara yang diatur (unik; satu pengecualian per tanggal)
 *  - maks        : kapasitas khusus (jumlah pemesanan selain Dibatalkan yang boleh menempati tanggal itu); 0 = ditutup
 *  - catatan     : alasan internal admin (tidak ditampilkan ke pelanggan)
 *  - diatur_oleh : admin yang terakhir mengatur (NULL bila akunnya dihapus)
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('kapasitas_tanggal', function (Blueprint $t) {
            $t->id();
            $t->date('tanggal')->unique();
            $t->unsignedSmallInteger('maks');
            $t->string('catatan')->nullable();
            $t->foreignId('diatur_oleh')->nullable()->constrained('admin')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kapasitas_tanggal');
    }
};
