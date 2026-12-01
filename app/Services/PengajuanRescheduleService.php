<?php

namespace App\Services;

use App\Models\{Admin, Pelanggan, PengajuanReschedule, Pemesanan};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
 *
 * Sisi admin (tahap 5C-admin):
 *
 *  - setujui(): tanggal acara pesanan dipindah ke tanggal yang diminta, pengajuan menjadi Disetujui, dan perubahan dicatat di
 *               riwayat_reschedule (muncul di riwayat tanggal admin maupun pelanggan). Syarat: pengajuan masih Menunggu, pesanan
 *               masih berjalan, tanggal baru berbeda dari tanggal acara saat ini, tidak sudah lewat, dan kuotanya belum penuh.
 *               Jendela H-30..H-90 sengaja tidak dipaksakan: sama seperti reschedule manual admin, ini keputusan operasional admin
 *               (hari terus berjalan sejak pengajuan dikirim, jadi tanggal yang sah saat diajukan bisa melewati H-30 saat ditinjau).
 *  - tolak():   pengajuan menjadi Ditolak beserta alasan (catatan_admin, dilihat pelanggan); tanggal acara tidak disentuh.
 *
 * Keduanya memakai kunci baris di dalam transaksi dan membaca ulang pengajuan setelah terkunci, jadi persetujuan/penolakan ganda
 * (klik dua kali, dua admin bersamaan) hanya berhasil satu kali; yang kedua melihat status sudah berubah dan ditolak.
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

    /**
     * Setujui pengajuan. Urutan kunci: sentinel pemesanan (sama seperti ajukan() dan reschedule admin, mencegah deadlock),
     * lalu baris pengajuan, lalu baris pesanan. Melempar ValidationException dengan kunci 'pengajuan' untuk semua penolakan
     * aturan, jadi panel admin menampilkannya di kartu pengajuan (kunci 'tanggal_baru' akan membuka modal Ubah Tanggal).
     */
    public function setujui(PengajuanReschedule $pengajuan, Admin $admin, ?string $catatan = null): PengajuanReschedule
    {
        return DB::transaction(function () use ($pengajuan, $admin, $catatan) {
            $this->aturan->kunci();
            $r = PengajuanReschedule::whereKey($pengajuan->id)->lockForUpdate()->firstOrFail();
            $this->pastikanMenunggu($r);

            $p = Pemesanan::whereKey($r->pemesanan_id)->lockForUpdate()->firstOrFail();
            if (! $p->masihBerjalan()) {
                throw $this->galat('pengajuan', 'Pesanan ini sudah ' . ($p->status_pemesanan === 'Dibatalkan' ? 'dibatalkan' : 'selesai') . ', sehingga jadwalnya tidak dapat diubah. Tolak pengajuan ini bila perlu.');
            }

            $lama = $this->aturan->tanggal($p->tanggal_acara);
            $baru = $this->aturan->tanggal($r->tanggal_baru);
            if ($baru->equalTo($lama)) {
                throw $this->galat('pengajuan', 'Tanggal acara pesanan saat ini (' . tgl_long($lama) . ') sudah sama dengan tanggal yang diajukan, jadi tidak ada yang perlu dipindahkan. Tolak pengajuan ini bila tidak diperlukan.');
            }
            if ($baru->lt($this->aturan->hariIni())) {
                throw $this->galat('pengajuan', 'Tanggal yang diajukan (' . tgl_long($baru) . ') sudah terlewat, sehingga tidak dapat disetujui. Tolak pengajuan ini dan minta pelanggan mengajukan tanggal baru.');
            }

            // Kuota maksimal per tanggal berlaku juga untuk pemindahan ini (pesanan sendiri tidak dihitung). Pesan aslinya
            // memakai kunci 'tanggal_baru'; dialihkan ke 'pengajuan' agar tampil di kartu ini, bukan membuka modal Ubah Tanggal.
            try {
                $this->aturan->pastikanKuotaTersedia($baru, $p->id, 'tanggal_baru');
            } catch (ValidationException $e) {
                throw $this->galat('pengajuan', $e->errors()['tanggal_baru'][0] ?? 'Tanggal yang diajukan sudah penuh.');
            }

            // Riwayat yang sama dengan reschedule manual admin. Kolom alasan hanya 255 karakter, sedangkan alasan pelanggan bisa 500. Batas 254 karena Str::limit menambahkan '…' di luar batas, jadi totalnya tepat 255.
            $p->reschedule()->create([
                'admin_id' => $admin->id,
                'tanggal_lama' => $lama->toDateString(),
                'tanggal_baru' => $baru->toDateString(),
                'alasan' => Str::limit('Pengajuan pelanggan: ' . $r->alasan, 254, '…'),
            ]);
            $p->update(['tanggal_acara' => $baru->toDateString()]);

            $r->update([
                'status' => PengajuanReschedule::DISETUJUI,
                'catatan_admin' => filled($catatan) ? trim($catatan) : null,
                'diproses_oleh' => $admin->id,
                'diproses_pada' => now(),
            ]);

            return $r;
        });
    }

    /** Tolak pengajuan dengan alasan (dilihat pelanggan). Tanggal acara pesanan tidak diubah; pelanggan boleh mengajukan lagi. */
    public function tolak(PengajuanReschedule $pengajuan, Admin $admin, string $alasan): PengajuanReschedule
    {
        return DB::transaction(function () use ($pengajuan, $admin, $alasan) {
            $r = PengajuanReschedule::whereKey($pengajuan->id)->lockForUpdate()->firstOrFail();
            $this->pastikanMenunggu($r);

            $r->update([
                'status' => PengajuanReschedule::DITOLAK,
                'catatan_admin' => trim($alasan),
                'diproses_oleh' => $admin->id,
                'diproses_pada' => now(),
            ]);

            return $r;
        });
    }

    /** Hanya pengajuan berstatus Menunggu yang bisa diproses; yang sudah disetujui/ditolak tidak bisa diubah lagi. */
    private function pastikanMenunggu(PengajuanReschedule $r): void
    {
        if ($r->status !== PengajuanReschedule::MENUNGGU) {
            throw $this->galat('pengajuan', 'Pengajuan ini sudah diproses (' . $r->status . ') dan tidak dapat diubah lagi.');
        }
    }

    private function galat(string $kolom, string $pesan): ValidationException
    {
        return ValidationException::withMessages([$kolom => $pesan]);
    }
}
