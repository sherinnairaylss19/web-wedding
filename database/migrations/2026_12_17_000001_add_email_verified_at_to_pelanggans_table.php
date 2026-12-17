<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Verifikasi email akun pelanggan.
 *
 * email_verified_at NULL = email belum dibuktikan milik pendaftar (tautan verifikasi belum diklik).
 * Akun yang SUDAH ADA sebelum fitur ini dianggap terverifikasi (diisi waktu migrasi), supaya pelanggan lama
 * yang punya pesanan berjalan tidak terkunci dari akunnya. Hanya akun baru yang wajib memverifikasi email.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('pelanggans', function (Blueprint $t) {
            $t->timestamp('email_verified_at')->nullable()->after('email');
        });

        DB::table('pelanggans')->whereNull('email_verified_at')->update(['email_verified_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('pelanggans', function (Blueprint $t) {
            $t->dropColumn('email_verified_at');
        });
    }
};
