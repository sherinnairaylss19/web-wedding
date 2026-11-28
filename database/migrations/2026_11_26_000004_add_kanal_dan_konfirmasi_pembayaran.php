<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dukungan Virtual Account dan transfer manual via WhatsApp Ike's Gallery.
 *
 * pembayaran.metode_bayar (enum Tunai|Transfer) SENGAJA tidak diubah: secara keuangan VA dan transfer manual sama-sama
 * "Transfer". Yang membedakan dicatat di kolom baru:
 *  - pembayaran.kanal      : 'Virtual Account' | 'Transfer Manual' (NULL untuk data lama / pembayaran tunai)
 *  - pembayaran.referensi  : nomor VA / kode referensi transaksi (opsional)
 *
 * konfirmasi_pembayaran: bukti transfer yang dikirim klien dan MENUNGGU diverifikasi admin. Tabel ini terpisah dari
 * pembayaran agar pembayaran yang belum diverifikasi tidak ikut terhitung di terbayar(), status DP/Lunas, piutang,
 * dan laporan keuangan. Setelah admin menerima, barulah baris pembayaran dibuat dan ditautkan (pembayaran_id);
 * status pemesanan.status_pembayaran (Belum Bayar / DP / Lunas) tetap dihitung oleh Pemesanan::refreshPembayaran().
 * File bukti disimpan di disk privat 'local' (bukan publik), sama seperti bukti pembayaran admin.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('pembayaran', function (Blueprint $t) {
            $t->string('kanal', 20)->nullable()->after('metode_bayar');
            $t->string('referensi', 60)->nullable()->after('kanal');
        });

        Schema::create('konfirmasi_pembayaran', function (Blueprint $t) {
            $t->id();
            $t->foreignId('pemesanan_id')->constrained('pemesanan')->restrictOnDelete();
            $t->foreignId('pelanggan_id')->nullable()->constrained('pelanggans')->nullOnDelete();
            $t->string('jenis_pembayaran', 12);                 // DP | Pelunasan
            $t->string('kanal', 20);                            // Virtual Account | Transfer Manual
            $t->unsignedBigInteger('nominal');
            $t->date('tanggal_bayar');
            $t->string('bukti_transfer')->nullable();           // path di disk 'local'
            $t->string('referensi', 60)->nullable();
            $t->string('catatan')->nullable();                  // catatan dari klien
            $t->string('status', 12)->default('Menunggu');      // Menunggu | Diterima | Ditolak
            $t->string('alasan_tolak')->nullable();
            $t->foreignId('diverifikasi_oleh')->nullable()->constrained('admin')->restrictOnDelete();
            $t->timestamp('diverifikasi_pada')->nullable();
            $t->foreignId('pembayaran_id')->nullable()->constrained('pembayaran')->restrictOnDelete();
            $t->timestamps();

            $t->index(['pemesanan_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('konfirmasi_pembayaran');

        Schema::table('pembayaran', function (Blueprint $t) {
            $t->dropColumn(['kanal', 'referensi']);
        });
    }
};
