<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Token reset password khusus akun pelanggan (broker 'pelanggans' di config/auth.php).
 *
 * Sengaja TIDAK memakai tabel bawaan password_reset_tokens: tabel itu dikunci per email dan dipakai broker admin ('users'),
 * sehingga permintaan reset pelanggan dan admin dengan email yang sama akan saling menimpa token.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('pelanggan_password_reset_tokens', function (Blueprint $t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pelanggan_password_reset_tokens');
    }
};
