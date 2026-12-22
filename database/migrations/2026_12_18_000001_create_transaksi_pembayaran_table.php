<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transaksi gateway pembayaran (Virtual Account dinamis): satu baris = satu tagihan VA yang diterbitkan untuk satu pesanan.
 *
 * Tabel ini TERPISAH dari `pembayaran` dan `konfirmasi_pembayaran` agar:
 *  - tagihan yang belum dibayar tidak ikut terhitung di terbayar(), status DP/Lunas, piutang, dan laporan keuangan;
 *  - kunci idempotensi webhook (id_transaksi_gateway, order_id) tidak hilang saat admin menghapus lunak sebuah pembayaran
 *    (pembayaran memakai soft delete, sehingga webhook yang diulang tidak boleh membuat pembayaran baru).
 *
 * Kolom yang menentukan validasi dan masa berlaku:
 *  - jenis             : DP | Pelunasan (sama dengan pembayaran.jenis_pembayaran);
 *  - nominal           : jumlah rupiah yang DITAGIH pada VA ini (closed amount). Notifikasi bayar yang nominalnya berbeda
 *                        tidak pernah diterima otomatis, tetapi ditandai "Perlu Ditinjau";
 *  - kedaluwarsa_pada  : batas akhir VA dapat dibayar. Untuk VA DP nilainya sama dengan pemesanan.soft_lock_sampai.
 *
 * Status: Menunggu | Dibayar | Kedaluwarsa | Dibatalkan | Perlu Ditinjau.
 * Tidak ada kredensial atau rahasia apa pun di tabel ini; payload_terakhir hanya memuat isi notifikasi gateway.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('transaksi_pembayaran', function (Blueprint $t) {
            $t->id();
            $t->foreignId('pemesanan_id')->constrained('pemesanan')->restrictOnDelete();
            $t->string('jenis', 12);                                   // DP | Pelunasan
            $t->unsignedBigInteger('nominal');                         // rupiah yang ditagih
            $t->string('bank', 20);
            $t->string('nomor_va', 30)->nullable();                    // diisi setelah gateway menerbitkan VA
            $t->string('gateway', 20);                                 // fake | midtrans (nama driver yang menerbitkan)
            $t->string('order_id', 50)->unique();                      // mis. IKG-2026-001-DP-1 (dikirim ke gateway)
            $t->string('id_transaksi_gateway', 80)->nullable()->unique();
            $t->string('status', 16)->default('Menunggu');             // Menunggu | Dibayar | Kedaluwarsa | Dibatalkan | Perlu Ditinjau
            $t->dateTime('kedaluwarsa_pada');                          // batas akhir VA dapat dibayar
            $t->dateTime('dibayar_pada')->nullable();                  // waktu bayar menurut gateway
            $t->foreignId('pembayaran_id')->nullable()->constrained('pembayaran')->restrictOnDelete();
            $t->string('catatan_tinjau')->nullable();                  // alasan status "Perlu Ditinjau"
            $t->json('payload_terakhir')->nullable();                  // isi notifikasi gateway terakhir
            $t->timestamps();

            $t->index(['pemesanan_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaksi_pembayaran');
    }
};
