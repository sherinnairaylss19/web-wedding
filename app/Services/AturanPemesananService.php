<?php

namespace App\Services;

use App\Models\{KapasitasTanggal, Layanan, Pemesanan};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aturan bisnis pemesanan (angka-angkanya di config ikes.pemesanan):
 *  - jendela tanggal acara: paling cepat H-30, paling lambat H-90 dari hari ini, dihitung dalam WIB (Asia/Jakarta)
 *    apa pun zona waktu aplikasi;
 *  - kuota: maksimal 3 pemesanan per tanggal acara (pesanan Dibatalkan tidak menempati kuota). Admin dapat menetapkan kapasitas khusus
 *    untuk tanggal tertentu (tabel kapasitas_tanggal, App\Services\KapasitasTanggalService); tanggal tanpa pengecualian memakai angka bawaan;
 *  - maksimal 2 layanan berbeda per pemesanan, dan paling banyak 1 di antaranya paket Wedding;
 *  - 1 akun pelanggan = 1 pemesanan aktif (Menunggu Konfirmasi / Dikonfirmasi) pada satu waktu.
 *
 * Aturan yang bergantung pada data (kuota, 1 user = 1 pemesanan aktif) harus dipanggil di dalam DB::transaction yang
 * juga menyimpan pesanannya, setelah kunci(): tanpa itu dua pemesanan bersamaan sama-sama lolos pengecekan.
 */
class AturanPemesananService
{
    public const ZONA = 'Asia/Jakarta';

    /** Kapasitas BAWAAN per tanggal (config). Untuk kapasitas pada tanggal tertentu (memperhitungkan pengaturan admin) pakai maksPadaTanggal(). */
    public function maksPerTanggal(): int { return (int) config('ikes.pemesanan.maks_per_tanggal'); }

    /** Pengecualian kapasitas yang diatur admin untuk tanggal ini, atau null bila tanggal memakai kapasitas bawaan. */
    public function kapasitasKhusus(string|\DateTimeInterface $tgl): ?KapasitasTanggal
    {
        return KapasitasTanggal::query()->whereDate('tanggal', $this->tanggal($tgl)->toDateString())->first();
    }

    /** Kapasitas efektif pada tanggal ini: pengaturan admin bila ada (0 = ditutup), selain itu kapasitas bawaan. */
    public function maksPadaTanggal(string|\DateTimeInterface $tgl): int
    {
        $k = $this->kapasitasKhusus($tgl);

        return $k ? (int) $k->maks : $this->maksPerTanggal();
    }

    /**
     * Pengecualian kapasitas di dalam jendela H-30..H-90: ['Y-m-d' => kapasitas khusus]. Untuk form pemesanan (menampilkan sisa slot
     * dan mengunci tanggal yang ditutup) tanpa query per tanggal.
     *
     * @return array<string, int>
     */
    public function kapasitasKhususDalamJendela(): array
    {
        [$awal, $akhir] = $this->jendela();

        return KapasitasTanggal::query()
            ->whereDate('tanggal', '>=', $awal->toDateString())
            ->whereDate('tanggal', '<=', $akhir->toDateString())
            ->orderBy('tanggal')->get()
            ->mapWithKeys(fn (KapasitasTanggal $k) => [$k->tanggal->toDateString() => (int) $k->maks])
            ->all();
    }

    /**
     * Ringkasan kuota untuk sekumpulan tanggal sekaligus (daftar admin; satu query pesanan + satu query pengecualian, bukan per tanggal).
     * Hanya MEMBACA: pemanggil melepas soft-lock kedaluwarsa lebih dulu bila ingin angka yang akurat.
     *
     * @param  iterable<string|\DateTimeInterface|null>  $tanggal
     * @return array<string, array{terpakai: int, maks: int, sisa: int, khusus: bool}>
     */
    public function ringkasanKuota(iterable $tanggal): array
    {
        $daftar = collect($tanggal)->filter()->map(fn ($t) => $this->tanggal($t)->toDateString())->unique()->values();
        if ($daftar->isEmpty()) {
            return [];
        }

        $terpakai = Pemesanan::query()->menempatiKuota()
            ->whereDate('tanggal_acara', '>=', $daftar->min())
            ->whereDate('tanggal_acara', '<=', $daftar->max())
            ->selectRaw('DATE(tanggal_acara) as tgl, COUNT(*) as jumlah')
            ->groupBy('tgl')
            ->pluck('jumlah', 'tgl')
            ->mapWithKeys(fn ($n, $t) => [substr((string) $t, 0, 10) => (int) $n]);
        $khusus = KapasitasTanggal::query()
            ->whereDate('tanggal', '>=', $daftar->min())
            ->whereDate('tanggal', '<=', $daftar->max())
            ->get()->mapWithKeys(fn (KapasitasTanggal $k) => [$k->tanggal->toDateString() => (int) $k->maks]);

        return $daftar->mapWithKeys(function (string $t) use ($terpakai, $khusus) {
            $maks = $khusus->has($t) ? (int) $khusus[$t] : $this->maksPerTanggal();
            $n = (int) ($terpakai[$t] ?? 0);

            return [$t => ['terpakai' => $n, 'maks' => $maks, 'sisa' => max(0, $maks - $n), 'khusus' => $khusus->has($t)]];
        })->all();
    }
    public function maksLayanan(): int { return (int) config('ikes.pemesanan.maks_layanan'); }

    /**
     * Pesan galat bila pilihan memuat lebih dari satu paket Wedding berbeda; null bila aman. Kategori selalu dibaca dari database.
     *
     * @param iterable<mixed> $layananIds
     */
    public function pesanJikaWeddingGanda(iterable $layananIds): ?string
    {
        $ids = collect($layananIds)->filter(fn ($id) => is_numeric($id))->unique();
        $wedding = Layanan::query()->whereIn('id', $ids)->where('kategori', 'Wedding')->orderBy('id')->pluck('nama');

        return $wedding->count() > 1
            ? 'Satu pemesanan hanya boleh berisi 1 paket Wedding (Anda memilih: ' . $wedding->implode(', ') . '). Sisakan satu paket Wedding; baris lainnya hanya untuk Catering.'
            : null;
    }

    /** Lama soft-lock slot tanggal (jam) sejak pesanan dibuat; 0 = soft-lock nonaktif. */
    public function softLockJam(): int { return max(0, (int) config('ikes.pemesanan.soft_lock_jam')); }

    /** Tenggat soft-lock untuk pesanan yang dibuat sekarang, atau null bila soft-lock nonaktif. */
    public function softLockSampai(): ?Carbon
    {
        $jam = $this->softLockJam();

        return $jam > 0 ? now()->addHours($jam) : null;
    }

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
        // Pesanan yang soft-lock-nya sudah lewat dilepas dulu agar sisa kuota yang dilaporkan akurat.
        app(PelepasanKedaluwarsaService::class)->lepasPadaTanggal($tgl);

        return max(0, $this->maksPadaTanggal($tgl) - $this->jumlahPadaTanggal($tgl, $kecualiId));
    }

    /**
     * Tolak bila tanggal sudah penuh. Pakai locking read, jadi panggil di dalam transaksi setelah kunci().
     * $kecualiId: id pemesanan yang sedang dipindah (reschedule) agar tidak menghitung dirinya sendiri.
     */
    public function pastikanKuotaTersedia(string|\DateTimeInterface $tgl, ?int $kecualiId = null, string $kolom = 'tanggal_acara'): void
    {
        // Auto-release ringan: pesanan belum bayar yang lewat tenggat pada tanggal ini dilepas dulu (sentinel sudah dipegang pemanggil,
        // jadi urutan kunci tetap sentinel -> baris). Tanggal yang "penuh" hanya karena slot kedaluwarsa pun menjadi tersedia.
        app(PelepasanKedaluwarsaService::class)->lepasPadaTanggal($tgl);

        // Kapasitas pada tanggal ini: pengaturan admin (kapasitas_tanggal) bila ada, selain itu bawaan config. 0 = tanggal ditutup.
        $maks = $this->maksPadaTanggal($tgl);
        if ($this->jumlahPadaTanggal($tgl, $kecualiId, true) >= $maks) {
            throw ValidationException::withMessages([
                $kolom => $maks === 0
                    ? 'Tanggal ' . tgl_long($tgl) . ' ditutup untuk pemesanan baru. Silakan pilih tanggal lain.'
                    : 'Tanggal ' . tgl_long($tgl) . ' sudah penuh (maksimal ' . $maks . ' pemesanan per tanggal). Silakan pilih tanggal lain.',
            ]);
        }
    }

    /**
     * Kuota terpakai per tanggal di dalam jendela H-30..H-90: ['Y-m-d' => jumlah pesanan yang menempati kuota], hanya tanggal yang
     * sudah punya pesanan. Untuk menampilkan ketersediaan di form (sisa = maks_per_tanggal - terpakai). Pesanan belum bayar yang
     * soft-lock-nya sudah lewat dilepas lebih dulu, jadi angkanya tidak menghitung slot yang sudah kedaluwarsa.
     *
     * @return array<string, int>
     */
    public function kuotaTerpakaiDalamJendela(): array
    {
        app(PelepasanKedaluwarsaService::class)->lepasSemua();
        [$awal, $akhir] = $this->jendela();

        return Pemesanan::query()->menempatiKuota()
            ->whereDate('tanggal_acara', '>=', $awal->toDateString())
            ->whereDate('tanggal_acara', '<=', $akhir->toDateString())
            ->selectRaw('DATE(tanggal_acara) as tgl, COUNT(*) as jumlah')
            ->groupBy('tgl')
            ->orderBy('tgl')
            ->pluck('jumlah', 'tgl')
            ->mapWithKeys(fn ($n, $t) => [substr((string) $t, 0, 10) => (int) $n])
            ->all();
    }

    /** Tanggal ('Y-m-d') di dalam jendela H-30..H-90 yang kuotanya sudah penuh; untuk mengunci tanggal di form/kalender. */
    public function tanggalPenuhDalamJendela(): array
    {
        $maks = $this->maksPerTanggal();
        $terpakai = $this->kuotaTerpakaiDalamJendela();
        $khusus = $this->kapasitasKhususDalamJendela();

        // Tanggal yang punya pesanan ATAU pengaturan kapasitas khusus (termasuk tanggal ditutup yang masih kosong, kapasitas 0).
        $penuh = array_values(array_filter(
            array_unique(array_merge(array_keys($terpakai), array_keys($khusus))),
            fn (string $t) => ($terpakai[$t] ?? 0) >= ($khusus[$t] ?? $maks)
        ));
        sort($penuh);

        return $penuh;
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
