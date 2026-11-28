<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nomor WhatsApp pada profil akun pelanggan.
 *
 * Dipakai untuk mengisi otomatis form pemesanan dan ditampilkan di halaman akun. Nullable karena akun yang dibuat
 * sebelum kolom ini ada belum punya nomor; mereka melengkapinya di halaman akun atau saat memesan pertama kali.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('pelanggans', function (Blueprint $t) {
            $t->string('no_hp', 25)->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('pelanggans', function (Blueprint $t) {
            $t->dropColumn('no_hp');
        });
    }
};
