<?php

namespace App\Services\Gateway;

use App\Models\Pembayaran;
use App\Models\Pemesanan;
use App\Models\TransaksiPembayaran;

/** Hasil pemrosesan satu notifikasi gateway oleh PembayaranGatewayService. */
final class HasilPemrosesan
{
    public const DITERIMA = 'diterima';                    // Pembayaran dibuat, status pesanan dihitung ulang
    public const DUPLIKAT = 'duplikat';                    // sudah pernah diproses; tidak ada perubahan
    public const DITINJAU = 'ditinjau';                    // dana masuk tetapi tidak lolos pemeriksaan; menunggu keputusan admin
    public const KEDALUWARSA = 'kedaluwarsa';              // VA ditandai kedaluwarsa
    public const DIBATALKAN = 'dibatalkan';                // VA ditandai dibatalkan/gagal
    public const MENUNGGU = 'menunggu';                    // gateway hanya memberi kabar VA masih menunggu; tidak ada perubahan
    public const TIDAK_DIKENAL = 'tidak_dikenal';          // tidak ada transaksi yang cocok
    public const SIGNATURE_SALAH = 'signature_salah';      // ditolak sebelum diproses
    public const PAYLOAD_TIDAK_VALID = 'payload_tidak_valid';

    public function __construct(
        public readonly string $kode,
        public readonly ?TransaksiPembayaran $transaksi = null,
        public readonly ?Pembayaran $pembayaran = null,
        public readonly ?string $catatan = null,
        public readonly ?Pemesanan $pemesanan = null,
        public readonly bool $pesananDikonfirmasi = false,
    ) {}

    /** Status HTTP untuk webhook: hanya notifikasi palsu/rusak yang ditolak; selebihnya 200 agar gateway tidak mengulang tanpa henti. */
    public function httpStatus(): int
    {
        return match ($this->kode) {
            self::SIGNATURE_SALAH => 401,
            self::PAYLOAD_TIDAK_VALID => 400,
            default => 200,
        };
    }

    public function diterima(): bool
    {
        return $this->kode === self::DITERIMA;
    }
}
