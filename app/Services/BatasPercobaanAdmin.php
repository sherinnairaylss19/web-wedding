<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Pembatas percobaan autentikasi ADMIN per KOMBINASI identitas (email) + IP (sha1 dari "identitas|ip"; huruf kecil, tanpa spasi tepi).
 *
 * Padanan App\Services\BatasPercobaanAuth untuk panel admin, dengan awalan kunci sendiri agar hitungan admin dan pelanggan tidak
 * pernah bercampur. Batas dibaca dari config ikes.admin.batas.{aksi}: aksi = login | ganti_password (aksi baru, mis. 'dua_faktor',
 * cukup menambah barisnya di config). Pesan penguncian sama untuk email terdaftar maupun tidak (kunci hanya turunan teks email),
 * jadi pembatas ini tidak membuka celah enumerasi.
 */
class BatasPercobaanAdmin
{
    public function kunci(string $aksi, Request $request, ?string $identitas): string
    {
        return 'admin-auth:' . $aksi . ':' . sha1(Str::lower(trim((string) $identitas)) . '|' . $request->ip());
    }

    public function terkunci(string $aksi, Request $request, ?string $identitas): bool
    {
        return RateLimiter::tooManyAttempts($this->kunci($aksi, $request, $identitas), $this->maks($aksi));
    }

    /** Catat satu percobaan gagal; hitungan berakhir sendiri setelah config ikes.admin.batas.{aksi}.detik. */
    public function catat(string $aksi, Request $request, ?string $identitas): void
    {
        RateLimiter::hit($this->kunci($aksi, $request, $identitas), $this->detik($aksi));
    }

    public function bersihkan(string $aksi, Request $request, ?string $identitas): void
    {
        RateLimiter::clear($this->kunci($aksi, $request, $identitas));
    }

    public function pesan(string $aksi, Request $request, ?string $identitas): string
    {
        $menit = max(1, (int) ceil(RateLimiter::availableIn($this->kunci($aksi, $request, $identitas)) / 60));

        return "Terlalu banyak percobaan. Silakan coba lagi dalam {$menit} menit.";
    }

    private function maks(string $aksi): int
    {
        return max(1, (int) config("ikes.admin.batas.{$aksi}.maks", 5));
    }

    private function detik(string $aksi): int
    {
        return max(1, (int) config("ikes.admin.batas.{$aksi}.detik", 900));
    }
}
