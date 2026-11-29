<?php

namespace App\Services;

use App\Models\Pelanggan;
use App\Models\Pemesanan;
use Illuminate\Database\Eloquent\Collection;

/**
 * Aturan kelayakan testimoni (satu sumber kebenaran untuk controller, tampilan, dan test).
 *
 * Sebuah pesanan layak diberi testimoni bila SEMUA syarat ini terpenuhi:
 *   1. Pesanan milik akun pelanggan yang sedang login (pemesanan.pelanggan_id = akun). Pesanan lama / tamu tanpa akun
 *      tidak pernah dimiliki siapa pun, jadi tidak bisa diberi testimoni baru. Testimoni lama yang sudah ada tidak diubah.
 *   2. Status pesanan "Selesai" (lihat Pemesanan::STATUS_LAYAK_TESTIMONI). Pesanan yang masih berjalan atau Dibatalkan belum layak.
 *   3. Pesanan belum punya testimoni (satu pesanan = satu testimoni; dijaga juga oleh unique testimoni.pemesanan_id).
 *   4. Pesanan tidak dihapus lunak.
 *
 * Pesan untuk "bukan milik akun ini", "pesanan lama tanpa akun", "kode tidak ada", dan "pesanan terhapus" sengaja sama persis
 * agar pengguna yang login tidak bisa menebak kode pesanan milik orang lain.
 */
class KelayakanTestimoniService
{
    public const PESAN_TIDAK_DITEMUKAN = 'Kode pemesanan tidak ditemukan di akun Anda. Periksa kembali kodenya.';
    public const PESAN_DIBATALKAN = 'Pesanan yang dibatalkan tidak dapat diberi testimoni.';
    public const PESAN_SUDAH_ADA = 'Testimoni untuk kode pemesanan ini sudah pernah dikirim.';

    /** Pesanan dengan kode ini yang MILIK akun tersebut; null bila tidak ada, milik orang lain, atau pesanan lama tanpa akun. */
    public function cariPesananMilik(int|string|null $pelangganId, string $kode): ?Pemesanan
    {
        if ($pelangganId === null || $pelangganId === '') {
            return null;
        }

        return Pemesanan::where('pelanggan_id', (int) $pelangganId)
            ->where('kode', strtoupper(trim($kode)))
            ->first();
    }

    /** Alasan pesanan belum layak (teks untuk pengguna), atau null bila layak. */
    public function kendala(?Pemesanan $pemesanan, int|string|null $pelangganId): ?string
    {
        if (! $pemesanan || $pemesanan->trashed() || ! $pemesanan->milikPelanggan($pelangganId)) {
            return self::PESAN_TIDAK_DITEMUKAN;
        }

        if ($pemesanan->status_pemesanan === 'Dibatalkan') {
            return self::PESAN_DIBATALKAN;
        }

        if (! $pemesanan->statusLayakTestimoni()) {
            return 'Testimoni hanya dapat dikirim setelah pesanan berstatus Selesai. Status pesanan ini: ' . $pemesanan->status_pemesanan . '.';
        }

        if ($pemesanan->testimoni()->exists()) {
            return self::PESAN_SUDAH_ADA;
        }

        return null;
    }

    public function layak(?Pemesanan $pemesanan, int|string|null $pelangganId): bool
    {
        return $this->kendala($pemesanan, $pelangganId) === null;
    }

    /** Pesanan milik akun ini yang saat ini layak diberi testimoni (untuk pilihan di form / halaman akun), terbaru dulu. */
    public function pesananLayak(Pelanggan $pelanggan): Collection
    {
        return $pelanggan->pemesanan()->layakTestimoni()->with('klien', 'detail.layanan')->orderByDesc('id')->get();
    }

    /**
     * Hanya id pesanan yang layak (satu query ringan) untuk menandai tombol "Beri Testimoni" di daftar pesanan akun.
     * Aturannya sama dengan pesananLayak(): milik akun, berstatus Selesai, belum punya testimoni, tidak terhapus lunak.
     *
     * @return array<int, int>
     */
    public function idPesananLayak(Pelanggan $pelanggan): array
    {
        return $pelanggan->pemesanan()->layakTestimoni()->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
