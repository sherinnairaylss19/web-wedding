<?php

namespace App\Services;

use RuntimeException;

/**
 * Pencarian alamat tidak bisa dilayani. Pesan untuk pengguna sudah aman ditampilkan (tidak memuat detail internal);
 * penyebab teknis hanya masuk ke log.
 */
class GeocodingGagal extends RuntimeException
{
    public function __construct(public readonly string $alasan, public readonly int $status = 503)
    {
        parent::__construct($alasan);
    }

    public function pesanPengguna(): string
    {
        return $this->status === 429
            ? 'Layanan pencarian sedang sibuk. Coba lagi sebentar lagi.'
            : 'Pencarian lokasi sedang tidak tersedia. Anda tetap bisa klik peta atau mengisi alamat secara manual.';
    }
}
