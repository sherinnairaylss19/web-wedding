<?php

namespace App\Services;

use App\Models\{Pelanggan, PengajuanReschedule, Pemesanan};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pengajuan reschedule mandiri oleh pelanggan. Mengajukan HANYA mencatat permintaan: tanggal acara pesanan tidak berubah
 * dan tanggal baru belum menempati kuota; admin yang memutuskan. Aturan (angka di config ikes.pemesanan):
 *
 *  - pesanan harus masih berjalan (Menunggu Konfirmasi / Dikonfirmasi), bukan Selesai atau Dibatalkan;
 *  - tanggal acara saat ini masih paling cepat reschedule_h_min hari lagi (WIB), jadi jadwal yang sudah dekat terkunci;
 *  - hanya satu pengajuan berstatus Menunggu per pesanan (mencegah kiriman ganda);
 *  - tanggal baru berbeda dari tanggal saat ini, berada di jendela H-h_min..H-h_maks (sama seperti saat memesan), dan
 *    kuotanya belum penuh (pesanan ini sendiri tidak dihitung).
 *
 * Semua aturan dicek ulang di dalam transaksi dengan kunci baris, jadi dua pengiriman bersamaan tidak sama-sama lolos.
 */
class PengajuanRescheduleService
{
    public function __construct(private AturanPemesananService $aturan) {}

    public function hMin(): int { return (int) config('ikes.pemesanan.reschedule_h_min'); }

    /**
     * Alasan pesanan ini belum/tidak dapat diajukan reschedule, atau null bila layak. Hanya membaca data: dipakai UI untuk
     * menampilkan form atau penjelasan, dan dipanggil ulang di dalam ajukan() setelah baris dikunci.
     */
    public function alasanTidakBisa(Pemesanan $p): ?string
    {
        if (! $p->masihBerjalan()) {
            return 'Pesanan ini sudah ' . ($p->status_pemesanan === 'Dibatalkan' ? 'dibatalkan' : 'selesai') . ', sehingga jadwalnya tidak dapat diajukan ulang.';
        }

        if ($p->pengajuanReschedule()->menunggu()->exists()) {
            return 'Masih ada pengajuan reschedule yang menunggu tanggapan tim kami. Pengajuan baru dapat dikirim setelah pengajuan tersebut diproses.';
        }

        $batas = $this->aturan->tanggal($p->tanggal_acara)->subDays($this->hMin());
        if ($this->aturan->hariIni()->gt($batas)) {
            return 'Pengajuan reschedule hanya dapat dilakukan paling lambat H-' . $this->hMin() . ' sebelum acara (batas ' . tgl_long($batas) . '). Jadwal Anda sudah terlalu dekat, silakan hubungi kami lewat WhatsApp.';
        }

        return null;
    }

    /**
     * Simpan pengajuan. Kepemilikan pesanan dicek ulang di sini (setelah baris dikunci), jadi service ini aman dipanggil dari
     * mana pun. Melempar ValidationException dengan kunci 'reschedule' (kelayakan) atau 'tanggal_baru' (tanggal).
     *
     * @param  array{tanggal_baru: string, alasan: string}  $d
     */
    public function ajukan(Pemesanan $pemesanan, Pelanggan $pelanggan, array $d): PengajuanReschedule
    {
        return DB::transaction(function () use ($pemesanan, $pelanggan, $d) {
            // Urutan kunci sama dengan alur pemesanan/reschedule admin (sentinel dulu, lalu baris) agar tidak deadlock.
            $this->aturan->kunci();
            $p = Pemesanan::whereKey($pemesanan->id)->lockForUpdate()->firstOrFail();
            abort_unless($p->milikPelanggan($pelanggan->id), 403);

            if ($galat = $this->alasanTidakBisa($p)) {
                throw $this->galat('reschedule', $galat);
            }

            $baru = $this->aturan->tanggal($d['tanggal_baru']);
            if ($baru->equalTo($this->aturan->tanggal($p->tanggal_acara))) {
                throw $this->galat('tanggal_baru', 'Tanggal baru harus berbeda dari tanggal acara Anda saat ini.');
            }

            [$awal, $akhir] = $this->aturan->jendela();
            if (! $baru->between($awal, $akhir)) {
                throw $this->galat('tanggal_baru', 'Tanggal baru harus berada antara ' . tgl_long($awal) . ' dan ' . tgl_long($akhir) . ' (H-' . config('ikes.pemesanan.h_min') . ' sampai H-' . config('ikes.pemesanan.h_maks') . ' dari hari ini).');
            }

            $this->aturan->pastikanKuotaTersedia($baru, $p->id, 'tanggal_baru');

            return $p->pengajuanReschedule()->create([
                'pelanggan_id' => $pelanggan->id,
                'tanggal_lama' => $p->tanggal_acara->toDateString(),
                'tanggal_baru' => $baru->toDateString(),
                'alasan' => trim($d['alasan']),
                'status' => PengajuanReschedule::MENUNGGU,
            ]);
        });
    }

    private function galat(string $kolom, string $pesan): ValidationException
    {
        return ValidationException::withMessages([$kolom => $pesan]);
    }
}
