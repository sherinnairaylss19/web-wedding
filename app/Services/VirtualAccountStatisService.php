<?php

namespace App\Services;

/**
 * Daftar Virtual Account statis usaha (config/pembayaran.php) yang siap ditampilkan ke pelanggan.
 *
 * Hanya membaca konfigurasi dan merapikannya; tidak menyentuh database maupun alur konfirmasi pembayaran.
 * Kanal yang belum dikonfigurasi (nomor kosong/tidak valid) dilewati tanpa galat.
 */
class VirtualAccountStatisService
{
    /** Batas wajar panjang nomor VA (digit); di luar itu dianggap salah isi dan kanalnya dilewati. */
    private const MAKS_DIGIT = 30;

    /**
     * @return list<array{kunci: string, bank: string, nomor: string, nomor_tampil: string, atas_nama: ?string, catatan: ?string}>
     *         'nomor' hanya berisi digit (untuk disalin); 'nomor_tampil' dikelompokkan per 4 digit agar mudah dibaca.
     */
    public function daftar(): array
    {
        $konfig = config('pembayaran.virtual_account');
        if (! is_array($konfig)) {
            return [];
        }

        $hasil = [];
        foreach ($konfig as $kunci => $k) {
            if (! is_array($k)) {
                continue;
            }

            $nomor = preg_replace('/\D+/', '', $this->teks($k['nomor'] ?? null) ?? '') ?? '';
            if ($nomor === '' || strlen($nomor) > self::MAKS_DIGIT) {
                continue;
            }

            $hasil[] = [
                'kunci' => (string) $kunci,
                'bank' => $this->teks($k['bank'] ?? null) ?? strtoupper((string) $kunci),
                'nomor' => $nomor,
                'nomor_tampil' => trim(chunk_split($nomor, 4, ' ')),
                'atas_nama' => $this->teks($k['atas_nama'] ?? null),
                'catatan' => $this->teks($k['catatan'] ?? null),
            ];
        }

        return $hasil;
    }

    /** Nilai skalar yang dirapikan; kosong/bukan skalar menjadi null. */
    private function teks(mixed $nilai): ?string
    {
        if (! is_scalar($nilai)) {
            return null;
        }
        $nilai = trim((string) $nilai);

        return $nilai === '' ? null : $nilai;
    }
}
