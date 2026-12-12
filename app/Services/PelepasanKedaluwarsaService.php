<?php

namespace App\Services;

use App\Models\Pemesanan;
use Illuminate\Support\Facades\DB;

/**
 * Auto-release soft-lock (tahap 5B-Client): membatalkan otomatis pesanan yang tidak dibayar sampai tenggat soft_lock_sampai,
 * sehingga kuota tanggalnya langsung kembali tersedia (pesanan Dibatalkan tidak lagi dihitung: Pemesanan::scopeMenempatiKuota).
 *
 * Yang dilepas (Pemesanan::scopeKedaluwarsaSoftLock): status Menunggu Konfirmasi + Belum Bayar, tenggat sudah lewat, tanpa
 * pembayaran, dan tanpa bukti transfer yang menunggu/diterima. Hard-lock: pesanan yang sudah mengunggah bukti, sudah punya
 * pembayaran DP, atau berstatus Dikonfirmasi tidak pernah disentuh. Pesanan lama tanpa tenggat (NULL) juga tidak pernah dilepas.
 *
 * Urutan kunci sama dengan modul reschedule dan pembatalan mandiri: sentinel pemesanan (AturanPemesananService::kunci()) lebih
 * dulu, lalu baris pesanan. Syarat dibaca ulang SETELAH kunci terpegang, jadi bila pelanggan mengirim bukti (yang mengunci baris
 * pesanan) tepat saat pelepasan berjalan, salah satunya menang: bukti tercatat lebih dulu = tidak dilepas; dilepas lebih dulu =
 * pengiriman bukti ditolak karena pesanan sudah Dibatalkan. Tiap pesanan diproses di transaksinya sendiri agar kunci singkat.
 *
 * Dipanggil dari: perintah `pemesanan:lepas-kedaluwarsa` (dijadwalkan), AturanPemesananService (pengecekan kuota / ketersediaan
 * tanggal), dan halaman status pelanggan untuk pesanan yang sedang dibuka.
 */
class PelepasanKedaluwarsaService
{
    public function __construct(private AturanPemesananService $aturan) {}

    /** Alasan yang tersimpan pada pesanan yang dilepas otomatis (dilihat pelanggan di halaman status). */
    public function alasan(): string
    {
        return 'Dibatalkan otomatis: batas waktu pembayaran DP terlewati tanpa bukti pembayaran, sehingga slot tanggal dilepas.';
    }

    /** Lepas semua pesanan kedaluwarsa. Mengembalikan jumlah pesanan yang dilepas. */
    public function lepasSemua(): int
    {
        return $this->lepasDaftar(Pemesanan::kedaluwarsaSoftLock()->pluck('id'));
    }

    /** Lepas pesanan kedaluwarsa pada satu tanggal acara saja (ringan; dipakai saat mengecek kuota tanggal itu). */
    public function lepasPadaTanggal(string|\DateTimeInterface $tgl): int
    {
        return $this->lepasDaftar(Pemesanan::kedaluwarsaSoftLock()->padaTanggal($this->aturan->tanggal($tgl))->pluck('id'));
    }

    /** Lepas satu pesanan bila memang kedaluwarsa. True bila baru saja dilepas. */
    public function lepasJikaKedaluwarsa(Pemesanan $p): bool
    {
        if (! Pemesanan::kedaluwarsaSoftLock()->whereKey($p->id)->exists()) {
            return false;
        }

        return $this->lepasSatu((int) $p->id);
    }

    /** @param iterable<int|string> $ids */
    private function lepasDaftar(iterable $ids): int
    {
        $n = 0;
        foreach ($ids as $id) {
            $n += $this->lepasSatu((int) $id) ? 1 : 0;
        }

        return $n;
    }

    private function lepasSatu(int $id): bool
    {
        if (! $this->terapkanPelepasan($id)) {
            return false;
        }

        // Notifikasi in-app untuk pelanggan (5E), dibuat SESUDAH transaksi pelepasan selesai; kegagalannya hanya dilaporkan dan tidak
        // pernah membatalkan pelepasan. Pesanan tanpa akun pelanggan tidak punya penerima, jadi tidak dibuatkan apa pun.
        if ($p = Pemesanan::find($id)) {
            app(NotifikasiService::class)->pesananDilepasOtomatis($p);
        }

        return true;
    }

    /** Transaksi pelepasan satu pesanan. True bila baru saja dilepas, false bila sudah tidak memenuhi syarat. */
    private function terapkanPelepasan(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $this->aturan->kunci();

            // Syarat (termasuk hard-lock) dibaca ulang setelah baris terkunci; hasil kosong = sudah dibayar/dibatalkan pihak lain.
            $p = Pemesanan::kedaluwarsaSoftLock()->whereKey($id)->lockForUpdate()->first();
            if (! $p) {
                return false;
            }

            $p->update([
                'status_pemesanan' => 'Dibatalkan',
                'alasan_batal' => $this->alasan(),
                'dibatalkan_pada' => now(),
                'dibatalkan_oleh' => Pemesanan::DIBATALKAN_SISTEM,
                // Tidak ada dana masuk (hard-lock menjamin), jadi tidak ada perlakuan dana yang perlu ditetapkan.
                'dana_batal' => null,
            ]);

            return true;
        });
    }
}
