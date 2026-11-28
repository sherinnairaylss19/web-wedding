<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Pencarian alamat (geocoding) dan pencarian alamat dari titik (reverse geocoding) lewat Nominatim / OpenStreetMap.
 *
 * Mematuhi kebijakan pemakaian Nominatim: satu permintaan per detik untuk SELURUH aplikasi (bukan per pengguna), User-Agent
 * yang mengidentifikasi aplikasi, hasil di-cache. Tidak ada autocomplete: pemanggilnya hanya dipicu tombol Cari / klik peta.
 *
 * Kegagalan apa pun (nonaktif, terlalu sibuk, jaringan, status bukan 2xx) dilempar sebagai GeocodingGagal. Hasil kosong
 * (tidak ditemukan) BUKAN kegagalan dan ikut di-cache.
 */
class GeocodingService
{
    public function aktif(): bool
    {
        return (bool) config('ikes.geocoder.aktif');
    }

    /**
     * @return list<array{label: string, nama: ?string, lat: float, lng: float}>
     *
     * @throws GeocodingGagal
     */
    public function cari(string $q): array
    {
        $q = trim((string) preg_replace('/\s+/u', ' ', $q));
        $kunci = 'geocode:cari:' . sha1(mb_strtolower($q));

        $tersimpan = Cache::get($kunci);
        if (is_array($tersimpan)) {
            return $tersimpan;
        }

        $data = $this->panggil('/search', ['q' => $q, 'countrycodes' => 'id', 'limit' => 5, 'addressdetails' => 0]);
        $hasil = collect(is_array($data) ? $data : [])
            ->filter(fn ($r) => is_array($r))
            ->map(fn (array $r) => $this->rapikan($r))
            ->filter()
            ->values()
            ->all();

        Cache::put($kunci, $hasil, $this->masaCache());

        return $hasil;
    }

    /**
     * Alamat terdekat dari sebuah titik, atau null bila tidak ditemukan.
     *
     * @return array{label: string, nama: ?string, lat: float, lng: float}|null
     *
     * @throws GeocodingGagal
     */
    public function balik(float $lat, float $lng): ?array
    {
        $kunci = sprintf('geocode:balik:%.5f,%.5f', $lat, $lng);

        $tersimpan = Cache::get($kunci);
        if (is_array($tersimpan)) {
            return $tersimpan ?: null;     // [] = pernah dicari dan tidak ada hasilnya
        }

        $data = $this->panggil('/reverse', ['lat' => $lat, 'lon' => $lng, 'zoom' => 18, 'addressdetails' => 0]);
        $hasil = (is_array($data) && ! isset($data['error'])) ? $this->rapikan($data + ['lat' => $lat, 'lon' => $lng]) : null;

        Cache::put($kunci, $hasil ?? [], $this->masaCache());

        return $hasil;
    }

    private function masaCache(): \DateTimeInterface
    {
        return now()->addHours(max(1, (int) config('ikes.geocoder.cache_jam')));
    }

    /** Satu baris hasil Nominatim -> bentuk ringkas, atau null bila tidak punya koordinat/alamat yang layak. */
    private function rapikan(array $r): ?array
    {
        $lat = $r['lat'] ?? null;
        $lon = $r['lon'] ?? null;
        $label = trim((string) ($r['display_name'] ?? ''));
        if (! is_numeric($lat) || ! is_numeric($lon) || $label === '') {
            return null;
        }

        $nama = trim((string) ($r['name'] ?? ''));

        return [
            'label' => mb_substr($label, 0, 255),
            'nama' => $nama !== '' ? mb_substr($nama, 0, 100) : null,
            'lat' => round((float) $lat, 7),
            'lng' => round((float) $lon, 7),
        ];
    }

    /** @throws GeocodingGagal */
    private function panggil(string $path, array $query): mixed
    {
        if (! $this->aktif()) {
            throw new GeocodingGagal('geocoder nonaktif');
        }

        // Kebijakan Nominatim: 1 permintaan per detik untuk seluruh aplikasi, jumlah semua pengguna.
        if (! RateLimiter::attempt('geocoder:global', 1, fn () => true, 1)) {
            throw new GeocodingGagal('melewati batas 1 permintaan per detik', 429);
        }

        try {
            $res = Http::timeout(max(1, (int) config('ikes.geocoder.timeout')))
                ->withUserAgent((string) config('ikes.geocoder.user_agent'))
                ->acceptJson()
                ->get(config('ikes.geocoder.url') . $path, $query + ['format' => 'jsonv2', 'accept-language' => 'id']);
        } catch (Throwable $e) {
            Log::warning('Geocoding gagal: ' . $e->getMessage());
            throw new GeocodingGagal('permintaan gagal');
        }

        if (! $res->successful()) {
            Log::warning('Geocoding mengembalikan status ' . $res->status() . ' untuk ' . $path);
            throw new GeocodingGagal('status ' . $res->status());
        }

        return $res->json();
    }
}
