<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kotak diskusi / catatan per pesanan (tahap 5D).
 *
 * Satu baris = satu pesan dalam percakapan antara pelanggan pemilik pesanan dan admin. Pesan terikat ke satu pesanan.
 *
 *  - pengirim_peran : 'pelanggan' atau 'admin' (siapa yang menulis)
 *  - pelanggan_id   : akun pelanggan pengirim (terisi bila pengirim_peran = pelanggan)
 *  - admin_id       : akun admin pengirim (terisi bila pengirim_peran = admin)
 *  - isi            : isi pesan (dibatasi 2-1000 karakter oleh Form Request, bukan oleh kolom)
 *
 * Aplikasi ini memakai dua tabel akun terpisah (pelanggans dan admin), jadi pengirim dicatat lewat dua kolom
 * relasi + penanda peran, bukan satu user_id. Pesan ikut terhapus bila pesanannya dihapus permanen (sama seperti
 * milestone_pesanan); pesanan sendiri hanya dihapus lunak sehingga percakapannya tetap ada. Bila akun pengirim
 * dihapus, pesannya tetap tersimpan (kolom relasi menjadi NULL). Tabel baru, jadi data lama tidak berubah.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('diskusi_pesanan', function (Blueprint $t) {
            $t->id();
            $t->foreignId('pemesanan_id')->constrained('pemesanan')->cascadeOnDelete();
            $t->string('pengirim_peran', 10);
            $t->foreignId('pelanggan_id')->nullable()->constrained('pelanggans')->nullOnDelete();
            $t->foreignId('admin_id')->nullable()->constrained('admin')->nullOnDelete();
            $t->text('isi');
            $t->timestamps();

            $t->index(['pemesanan_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('diskusi_pesanan');
    }
};
