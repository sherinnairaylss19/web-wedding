<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pusat notifikasi in-app (tahap 5E).
 *
 * Satu baris = satu notifikasi untuk satu penerima.
 *
 *  - tipe_penerima : 'pelanggan' atau 'admin'
 *  - pelanggan_id  : akun pelanggan penerima (terisi bila tipe_penerima = pelanggan)
 *  - admin_id      : khusus satu admin bila terisi; NULL pada tipe admin berarti kotak masuk bersama semua admin
 *  - pemesanan_id  : pesanan terkait (opsional)
 *  - jenis         : kategori peristiwa (diskusi, reschedule, pembatalan, ...), lihat App\Models\NotifikasiPesanan
 *  - url           : tujuan di dalam aplikasi (path relatif, mis. /cek-pesanan/IKG-2026-001#diskusi-pesanan)
 *  - kunci_unik    : penanda anti-duplikasi (mis. pengingat soft-lock per pesanan dan tenggatnya); NULL = tanpa batas
 *  - dibaca_pada   : NULL = belum dibaca
 *
 * Aplikasi memakai dua tabel akun terpisah (pelanggans dan admin), jadi penerima dicatat lewat dua kolom relasi + penanda tipe,
 * sama seperti diskusi_pesanan. Notifikasi ikut terhapus bila pesanan atau akun penerimanya dihapus permanen (pesanan sendiri
 * hanya dihapus lunak). Tabel baru, jadi data lama tidak berubah.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('notifikasi_pesanan', function (Blueprint $t) {
            $t->id();
            $t->string('tipe_penerima', 10);
            $t->foreignId('pelanggan_id')->nullable()->constrained('pelanggans')->cascadeOnDelete();
            $t->foreignId('admin_id')->nullable()->constrained('admin')->cascadeOnDelete();
            $t->foreignId('pemesanan_id')->nullable()->constrained('pemesanan')->cascadeOnDelete();
            $t->string('jenis', 40);
            $t->string('judul', 150);
            $t->string('pesan', 500);
            $t->string('url', 255)->nullable();
            $t->string('kunci_unik', 120)->nullable()->unique();
            $t->timestamp('dibaca_pada')->nullable();
            $t->timestamps();

            $t->index(['tipe_penerima', 'pelanggan_id', 'dibaca_pada'], 'notif_penerima_pelanggan_idx');
            $t->index(['tipe_penerima', 'admin_id', 'dibaca_pada'], 'notif_penerima_admin_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifikasi_pesanan');
    }
};
