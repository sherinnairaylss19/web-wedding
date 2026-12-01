<?php

namespace App\Services;

use App\Models\{Admin, DiskusiPesanan, Pelanggan, Pemesanan};
use Illuminate\Support\Facades\DB;

/**
 * Kotak diskusi per pesanan (tahap 5D): menyimpan pesan dari pelanggan pemilik pesanan atau dari admin.
 *
 * Aturan yang ditegakkan di sini (selain validasi bentuk di Form Request):
 *  - Pelanggan hanya boleh menulis di pesanan miliknya (dicek lagi walau Form Request sudah memeriksa: lapisan kedua).
 *  - pemesanan_id, peran, dan id pengirim ditetapkan server dari objek yang diberikan, bukan dari request body.
 *  - Penyimpanan berjalan dalam transaksi dengan baris pesanan dikunci (pola yang sama dengan controller lain);
 *    pesanan yang sudah dihapus lunak tidak ditemukan sehingga tidak bisa menerima pesan baru.
 */
class DiskusiPesananService
{
    public const ISI_MIN = 2;
    public const ISI_MAKS = 1000;

    /** Pesan dari pelanggan; 403 bila pesanan bukan miliknya. */
    public function kirimDariPelanggan(Pemesanan $pemesanan, Pelanggan $pelanggan, string $isi): DiskusiPesanan
    {
        abort_unless($pemesanan->milikPelanggan($pelanggan->id), 403);

        return $this->simpan($pemesanan, DiskusiPesanan::PERAN_PELANGGAN, $pelanggan->id, null, $isi);
    }

    /** Balasan / catatan dari admin; admin boleh menulis di pesanan mana pun. */
    public function kirimDariAdmin(Pemesanan $pemesanan, Admin $admin, string $isi): DiskusiPesanan
    {
        return $this->simpan($pemesanan, DiskusiPesanan::PERAN_ADMIN, null, $admin->id, $isi);
    }

    private function simpan(Pemesanan $pemesanan, string $peran, ?int $pelangganId, ?int $adminId, string $isi): DiskusiPesanan
    {
        return DB::transaction(function () use ($pemesanan, $peran, $pelangganId, $adminId, $isi) {
            // Kunci baris pesanan; firstOrFail memberi 404 bila pesanan sudah dihapus lunak.
            $p = Pemesanan::whereKey($pemesanan->id)->lockForUpdate()->firstOrFail();

            $pesan = new DiskusiPesanan(['isi' => trim($isi)]);   // hanya 'isi' yang mass-assignable
            $pesan->pemesanan_id = $p->id;
            $pesan->pengirim_peran = $peran;
            $pesan->pelanggan_id = $pelangganId;
            $pesan->admin_id = $adminId;
            $pesan->save();

            return $pesan;
        });
    }
}
