<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Pembatas percobaan autentikasi pelanggan per KOMBINASI email + IP (sha1 dari "email|ip"; email dinormalkan huruf kecil).
 *
 * Kombinasi ini menahan tebak-password terhadap satu akun dari satu sumber tanpa mengunci pemilik akun yang mengakses dari
 * jaringan lain, dan tanpa membuat seluruh pengguna satu IP bersama (kantor, warnet) saling mengunci. Batas dibaca dari
 * config ikes.auth.batas.{aksi}: aksi = login | daftar | lupa | reset | kirim_ulang.
 *
 * Pesan penguncian sama untuk email terdaftar maupun tidak (kuncinya hanya turunan teks email), jadi pembatas ini tidak
 * membuka celah enumerasi.
 */
class BatasPercobaanAuth
{
    public function kunci(string $aksi, Request $request, ?string $email): string
    {
        return 'pelanggan-auth:' . $aksi . ':' . sha1(Str::lower(trim((string) $email)) . '|' . $request->ip());
    }

    public function terkunci(string $aksi, Request $request, ?string $email): bool
    {
        return RateLimiter::tooManyAttempts($this->kunci($aksi, $request, $email), $this->maks($aksi));
    }

    /** Catat satu percobaan; hitungan berakhir sendiri setelah config ikes.auth.batas.{aksi}.detik. */
    public function catat(string $aksi, Request $request, ?string $email): void
    {
        RateLimiter::hit($this->kunci($aksi, $request, $email), $this->detik($aksi));
    }

    public function bersihkan(string $aksi, Request $request, ?string $email): void
    {
        RateLimiter::clear($this->kunci($aksi, $request, $email));
    }

    public function pesan(string $aksi, Request $request, ?string $email): string
    {
        $menit = max(1, (int) ceil(RateLimiter::availableIn($this->kunci($aksi, $request, $email)) / 60));

        return "Terlalu banyak percobaan. Silakan coba lagi dalam {$menit} menit.";
    }

    private function maks(string $aksi): int
    {
        return max(1, (int) config("ikes.auth.batas.{$aksi}.maks", 5));
    }

    private function detik(string $aksi): int
    {
        return max(1, (int) config("ikes.auth.batas.{$aksi}.detik", 300));
    }
}
