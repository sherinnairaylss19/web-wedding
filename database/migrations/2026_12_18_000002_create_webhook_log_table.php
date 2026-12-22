<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log setiap notifikasi (webhook) gateway pembayaran yang masuk: isi mentah, hasil verifikasi signature, dan hasil pemrosesan.
 * Dipakai untuk audit, penelusuran masalah, dan bahan peragaan saat demo. Tidak menyimpan kredensial; hanya isi yang dikirim gateway.
 *
 * hasil: diproses | diterima | duplikat | ditinjau | kedaluwarsa | dibatalkan | menunggu | tidak_dikenal | signature_salah |
 *        payload_tidak_valid | galat
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('webhook_log', function (Blueprint $t) {
            $t->id();
            $t->string('gateway', 20);
            $t->foreignId('transaksi_pembayaran_id')->nullable()->constrained('transaksi_pembayaran')->nullOnDelete();
            $t->string('id_transaksi_gateway', 80)->nullable()->index();
            $t->boolean('signature_valid')->nullable();               // NULL = belum/tidak dapat diperiksa
            $t->string('hasil', 30)->default('diproses')->index();
            $t->string('catatan')->nullable();
            $t->text('payload')->nullable();                           // isi mentah (dipotong bila sangat panjang)
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_log');
    }
};
