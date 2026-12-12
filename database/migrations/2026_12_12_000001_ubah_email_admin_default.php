<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Memindahkan akun admin default lama ke email admin yang baru (config ikes.admin_email).
 * Hanya kolom email (dan updated_at) yang diubah: id, password, dan relasi (riwayat reschedule dll.) tetap.
 * Bila email baru sudah dipakai admin lain, tidak ada data yang diubah atau dihapus; hanya dicatat di log.
 */
return new class extends Migration {
    private const EMAIL_LAMA = 'admin@ikesgallery.id';

    public function up(): void
    {
        $emailBaru = config('ikes.admin_email', 'ekimaulana102@gmail.com');

        if ($emailBaru === self::EMAIL_LAMA || ! DB::table('admin')->where('email', self::EMAIL_LAMA)->exists()) {
            return;
        }

        if (DB::table('admin')->where('email', $emailBaru)->exists()) {
            $pesan = "Email {$emailBaru} sudah dipakai admin lain. Akun lama " . self::EMAIL_LAMA . ' tidak diubah; periksa secara manual.';
            Log::warning($pesan);
            if (app()->runningInConsole()) {
                echo PHP_EOL . '  PERINGATAN: ' . $pesan . PHP_EOL;
            }

            return;
        }

        DB::table('admin')->where('email', self::EMAIL_LAMA)->update(['email' => $emailBaru, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Sengaja kosong: tidak bisa dibedakan apakah akun ber-email baru berasal dari migrasi ini atau dibuat langsung.
    }
};
