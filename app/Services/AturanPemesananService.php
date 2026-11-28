<?php

namespace App\Services;

use App\Models\Pemesanan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aturan bisnis pemesanan (angka-angkanya di config ikes.pemesanan):
 *  - jendela tanggal acara: paling cepat H-30, paling lambat H-90 dari hari ini, dihitung dalam WIB (Asia/Jakarta)
 *    apa pun zona waktu aplikasi;
 *  - kuota: maksimal 3 pemesanan per tanggal acara (pesanan Dibatalkan tidak menempati kuota);
 *  - maksimal 2 layanan berbeda per pemesanan;
 *  - 1 akun pelanggan = 1 pemesanan aktif (Menunggu Konfirmasi / Dikonfirmasi) pada satu waktu.
 *
 * Aturan yang bergantung pada data (kuota, 1 user = 1 pemesanan aktif) harus dipanggil di dalam DB::transaction yang
 * juga menyimpan pesanannya, setelah kunci(): tanpa itu dua pemesanan bersamaan sama-sama lolos pengecekan.
 */
class AturanPemesananService
{
    public const ZONA = 'Asia/Jakarta';

    public function maksPerTanggal(): int { return (int) config('ikes.pemesanan.maks_per_tanggal'); }
    public function maksLayanan(): int { return (int) config('ikes.pemesanan.maks_layanan'); }

    /** Awal hari ini menurut WIB. */
    public function hariIni(): Carbon
    {
        return now(self::ZONA)->startOfDay();
    }

    /** Tanggal (tanpa jam) dalam WIB dari string 'Y-m-d' atau objek tanggal. */
    public function tanggal(string|\DateTimeInterface $tgl): Carbon
    {
        $s = $tgl instanceof \DateTimeInterface ? $tgl->format('Y-m-d') : Carbon::parse($tgl)->format('Y-m-d');

        return Carbon::createFromFormat('Y-m-d', $s, self::ZONA)->startOfDay();
    }

    /** @return array{0: Carbon, 1: Carbon} tanggal acara paling cepat (H-min) dan paling lambat (H-maks), keduanya boleh dipilih. */
    public function jendela(): array
    {
        $h = $this->hariIni();

        return [
            $h->copy()->addDays((int) config('ikes.pemesanan.h_min')),
            $h->copy()->addDays((int) config('ikes.pemesanan.h_maks')),
        ];
    }

    /** Pesan galat bila tanggal di luar jendela H-30..H-90; null bila tanggal boleh dipilih. */
    public function pesanJikaDiLuarJendela(string|\DateTimeInterface $tgl): ?string
    {
        [$awal, $akhir] = $this->jendela();
        $t = $this->tanggal($tgl);

        if ($t->between($awal, $akhir)) {
            return null;
        }

        return $t->lt($awal)
            ? 'Pemesanan minimal H-' . config('ikes.pemesanan.h_min') . ' sebelum acara (paling cepat ' . tgl_long($awal) . '). Tanggal yang lebih dekat sudah dikunci.'
            : 'Pemesanan maksimal H-' . config('ikes.pemesanan.h_maks') . ' sebelum acara (paling lambat ' . tgl_long($akhir) . ').';
    }

    /**
     * Mutex pemesanan: mengunci satu baris sentinel (tahun 0) di tabel nomor_urut sampai transaksi selesai, sehingga
     * pemesanan dan reschedule diproses satu per satu. Mengunci baris pesanan saja tidak cukup karena pesanan baru
     * (yang belum ada barisnya) tidak ikut terkunci. WAJIB di dalam DB::transaction; panggil sebelum Pemesanan::buatKode()
     * agar urutan kunci selalu sama (sentinel dulu, lalu baris tahun) dan tidak terjadi deadlock.
     */
    public function kunci(): void
    {
        DB::table('nomor_urut')->insertOrIgnore(['tahun' => 0, 'terakhir' => 0]);
        DB::table('nomor_urut')->where('tahun', 0)->lockForUpdate()->value('terakhir');
    }

    /** Jumlah pemesanan yang menempati kuota pada tanggal itu. $kunci=true memakai locking read (di dalam transaksi). */
    public function jumlahPadaTanggal(string|\DateTimeInterface $tgl, ?int $kecualiId = null, bool $kunci = false): int
    {
        $q = Pemesanan::query()->padaTanggal($this->tanggal($tgl))->menempatiKuota()
            ->when($kecualiId, fn ($w) => $w->where('id', '!=', $kecualiId));

        if ($kunci) {
            $q->lockForUpdate();
        }

        return $q->get(['id'])->count();
    }

    public function kuotaTersisa(string|\DateTimeInterface $tgl, ?int $kecualiId = null): int
    {
        return max(0, $this->maksPerTanggal() - $this->jumlahPadaTanggal($tgl, $kecualiId));
    }

    /**
     * Tolak bila tanggal sudah penuh. Pakai locking read, jadi panggil di dalam transaksi setelah kunci().
     * $kecualiId: id pemesanan yang sedang dipindah (reschedule) agar tidak menghitung dirinya sendiri.
     */
    public function pastikanKuotaTersedia(string|\DateTimeInterface $tgl, ?int $kecualiId = null, string $kolom = 'tanggal_acara'): void
    {
        if ($this->jumlahPadaTanggal($tgl, $kecualiId, true) >= $this->maksPerTanggal()) {
            throw ValidationException::withMessages([
                $kolom => 'Tanggal ' . tgl_long($tgl) . ' sudah penuh (maksimal ' . $this->maksPerTanggal() . ' pemesanan per tanggal). Silakan pilih tanggal lain.',
            ]);
        }
    }

    /** Tanggal ('Y-m-d') di dalam jendela H-30..H-90 yang kuotanya sudah penuh; untuk mengunci tanggal di form/kalender. */
    public function tanggalPenuhDalamJendela(): array
    {
        [$awal, $akhir] = $this->jendela();

        return Pemesanan::query()->menempatiKuota()
            ->whereDate('tanggal_acara', '>=', $awal->toDateString())
            ->whereDate('tanggal_acara', '<=', $akhir->toDateString())
            ->selectRaw('DATE(tanggal_acara) as tgl')
            ->groupBy('tgl')
            ->havingRaw('COUNT(*) >= ?', [$this->maksPerTanggal()])
            ->pluck('tgl')
            ->map(fn ($t) => substr((string) $t, 0, 10))
            ->all();
    }

    /**
     * Pemesanan aktif milik akun ini bila aturan "1 akun = 1 pemesanan aktif" menyala, selain itu null. Hanya untuk
     * membaca (menyembunyikan tombol / mengarahkan di UI); penegakan sebenarnya tetap pastikanBelumPunyaPemesananAktif().
     */
    public function pemesananAktif(?int $pelangganId): ?Pemesanan
    {
        if (! $pelangganId || ! config('ikes.pemesanan.satu_pemesanan_aktif')) {
            return null;
        }

        return Pemesanan::where('pelanggan_id', $pelangganId)->aktif()->latest('id')->first(['id', 'kode']);
    }

    /** @param iterable<int|string|null> $layananIds */
    public function pastikanLayananMaksimal(iterable $layananIds): void
    {
        $jumlah = collect($layananIds)->filter()->unique()->count();
        if ($jumlah > $this->maksLayanan()) {
            throw ValidationException::withMessages([
                'items' => 'Maksimal ' . $this->maksLayanan() . ' layanan berbeda dalam satu pemesanan.',
            ]);
        }
    }

    /**
     * 1 akun pelanggan = 1 pemesanan aktif. Pesanan Selesai atau Dibatalkan tidak lagi dihitung, jadi pelanggan lama
     * boleh memesan lagi. Tamu (tanpa akun, $pelangganId null) tidak dibatasi di sini. Di dalam transaksi, setelah kunci().
     */
    public function pastikanBelumPunyaPemesananAktif(?int $pelangganId): void
    {
        if (! $pelangganId || ! config('ikes.pemesanan.satu_pemesanan_aktif')) {
            return;
        }

        $ada = Pemesanan::where('pelanggan_id', $pelangganId)->aktif()->lockForUpdate()->first(['id', 'kode']);
        if ($ada) {
            throw ValidationException::withMessages([
                'pemesanan' => "Akun Anda masih memiliki pemesanan aktif ({$ada->kode}). Satu akun hanya dapat memiliki satu pemesanan aktif; tunggu hingga selesai atau hubungi kami bila perlu mengubahnya.",
            ]);
        }
    }
}
