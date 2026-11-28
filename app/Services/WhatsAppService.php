<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Nomor WhatsApp: normalisasi, validasi format Indonesia (628...), pengecekan keaktifan, dan pengiriman lewat gateway.
 *
 * Gateway yang dipakai adalah Fonnte (config ikes.fonnte_token); tanpa token semua fitur gateway nonaktif dan alur
 * click-to-chat (wa.me) tetap berjalan. Pengecekan keaktifan bersifat fail-open: bila gateway tidak bisa dihubungi,
 * hasilnya null (tidak diketahui) dan pemesanan tidak diblokir.
 */
class WhatsAppService
{
    private const API = 'https://api.fonnte.com';

    /** 0812-xxx / +62 812 xxx / 0062812xxx / 812xxx -> 62812xxx. */
    public function normalisasi(?string $nomor): string
    {
        return normalisasi_hp($nomor);
    }

    /**
     * Format nomor seluler Indonesia yang sah setelah dinormalkan: 628 + 8 sampai 11 digit (total 11 sampai 14 digit).
     * Hanya memeriksa bentuk nomor, bukan apakah nomornya terdaftar di WhatsApp (lihat cekAktif).
     */
    public function formatValid(?string $nomor): bool
    {
        $mentah = trim((string) $nomor);
        if (! preg_match('/^\+?[0-9\s\-().]{9,25}$/', $mentah)) {
            return false;
        }

        return (bool) preg_match('/^628\d{8,11}$/', $this->normalisasi($mentah));
    }

    public function gatewayTersedia(): bool
    {
        return filled(config('ikes.fonnte_token'));
    }

    /**
     * Apakah nomor terdaftar di WhatsApp?
     *
     * @return bool|null true = terdaftar, false = dipastikan TIDAK terdaftar,
     *                   null = tidak diketahui (format salah, gateway nonaktif, gagal dihubungi, atau device terputus).
     *
     * Hasil pasti (true/false) disimpan di cache ikes.wa.cache_jam jam agar nomor yang sama tidak memanggil gateway
     * berulang; hasil null tidak di-cache sehingga dicoba lagi di permintaan berikutnya.
     */
    public function cekAktif(?string $nomor): ?bool
    {
        if (! $this->formatValid($nomor) || ! $this->gatewayTersedia()) {
            return null;
        }

        $norm = $this->normalisasi($nomor);
        $kunci = "wa-aktif:{$norm}";
        $tersimpan = Cache::get($kunci);
        if ($tersimpan !== null) {
            return (bool) $tersimpan;
        }

        try {
            $res = Http::timeout(5)
                ->withHeaders(['Authorization' => config('ikes.fonnte_token')])
                ->asForm()
                ->post(self::API . '/validate', ['target' => $norm, 'countryCode' => '62']);
        } catch (Throwable $e) {
            Log::warning('Pengecekan nomor WA gagal: ' . $e->getMessage());
            return null;
        }

        // Respons sukses Fonnte: {"status": true, "registered": [...], "not_registered": [...]}.
        // Gagal (token salah, device terputus, dst): {"status": false, "reason": "..."}.
        $j = $res->json();
        if (! $res->successful() || ! is_array($j) || ! ($j['status'] ?? false)) {
            return null;
        }

        $terdaftar = array_map('normalisasi_hp', (array) ($j['registered'] ?? []));
        $tidak = array_map('normalisasi_hp', (array) ($j['not_registered'] ?? []));

        $hasil = match (true) {
            in_array($norm, $terdaftar, true) => true,
            in_array($norm, $tidak, true) => false,
            default => null,
        };

        if ($hasil !== null) {
            Cache::put($kunci, $hasil, now()->addHours(max(1, (int) config('ikes.wa.cache_jam'))));
        }

        return $hasil;
    }

    /** Kirim pesan lewat gateway. Mengembalikan false (tanpa melempar) bila gateway nonaktif atau gagal. */
    public function kirim(string $target, string $pesan): bool
    {
        if (! $this->gatewayTersedia()) {
            return false;
        }

        try {
            return Http::timeout(5)
                ->withHeaders(['Authorization' => config('ikes.fonnte_token')])
                ->asForm()
                ->post(self::API . '/send', ['target' => $target, 'message' => $pesan, 'countryCode' => '62'])
                ->successful();
        } catch (Throwable $e) {
            Log::warning('Pengiriman WA gagal: ' . $e->getMessage());
            return false;
        }
    }

    /** Tautan click-to-chat ke WhatsApp Ike's Gallery (dipakai untuk transfer manual dan konsultasi). */
    public function urlChatOwner(?string $pesan = null): string
    {
        return 'https://wa.me/' . config('ikes.wa_number') . ($pesan ? '?text=' . rawurlencode($pesan) : '');
    }
}
