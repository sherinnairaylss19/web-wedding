<?php

namespace App\Services;

use App\Models\{Admin, KapasitasTanggal, Pemesanan};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pengaturan kapasitas khusus per tanggal oleh admin (tahap 5B-Admin) dan ringkasan keterisian tanggal untuk panel admin.
 *
 * Aturan:
 *  - Kapasitas khusus menggantikan kapasitas bawaan (config ikes.pemesanan.maks_per_tanggal) HANYA pada tanggal itu; semua hitungan sisa
 *    kuota, validasi pemesanan, reschedule, dan tampilan ketersediaan membacanya lewat AturanPemesananService::maksPadaTanggal().
 *  - Boleh 0 (tanggal ditutup bagi pemesanan baru) sampai MAKS_TERTINGGI. Tanggal yang sudah lewat tidak boleh diatur.
 *  - Kapasitas tidak boleh lebih kecil dari jumlah pesanan yang SAAT INI menempati tanggal itu (pesanan yang sudah ada tidak
 *    "terusir" diam-diam). Untuk menutup tanggal yang sudah punya pesanan, atur kapasitas = jumlah pesanan itu (tanggal menjadi penuh).
 *  - Pengaturan berjalan di dalam transaksi setelah AturanPemesananService::kunci() (urutan kunci sama dengan pemesanan/reschedule), dan
 *    soft-lock kedaluwarsa pada tanggal itu dilepas lebih dulu agar hitungan terpakai tidak menyertakan slot yang sudah mati.
 *
 * Ringkasan keterisian membedakan tiga jenis pesanan yang menempati kuota (saling lepas): soft-lock aktif (menunggu DP sebelum tenggat),
 * terkunci (hard-lock: dibayar / ada bukti menunggu atau diterima / Dikonfirmasi / Selesai), dan lainnya (pesanan lama tanpa tenggat).
 */
class KapasitasTanggalService
{
    /** Batas atas kapasitas khusus (menjaga input tetap masuk akal; kapasitas bawaan hanya 3). */
    public const MAKS_TERTINGGI = 50;

    public function __construct(private AturanPemesananService $aturan, private PelepasanKedaluwarsaService $pelepasan) {}

    /**
     * Atur (buat atau perbarui) kapasitas khusus satu tanggal. Melempar ValidationException dengan kunci 'tanggal' atau 'maks'.
     */
    public function simpan(Admin $admin, string $tanggal, int $maks, ?string $catatan = null): KapasitasTanggal
    {
        return DB::transaction(function () use ($admin, $tanggal, $maks, $catatan) {
            $this->aturan->kunci();
            $tgl = $this->aturan->tanggal($tanggal);

            if ($tgl->lt($this->aturan->hariIni())) {
                throw $this->galat('tanggal', 'Tanggal ' . tgl_long($tgl) . ' sudah lewat, sehingga kapasitasnya tidak dapat diatur.');
            }
            if ($maks < 0 || $maks > self::MAKS_TERTINGGI) {
                throw $this->galat('maks', 'Kapasitas harus antara 0 dan ' . self::MAKS_TERTINGGI . ' pemesanan.');
            }

            // Slot soft-lock yang sudah kedaluwarsa dilepas dulu, lalu hitung pesanan yang benar-benar menempati tanggal ini (locking read).
            $this->pelepasan->lepasPadaTanggal($tgl);
            $terpakai = $this->aturan->jumlahPadaTanggal($tgl, null, true);
            if ($maks < $terpakai) {
                throw $this->galat('maks', "Tanggal " . tgl_long($tgl) . " sudah ditempati {$terpakai} pemesanan, sehingga kapasitas tidak boleh di bawah {$terpakai}. Batalkan atau pindahkan pesanan terlebih dahulu bila kapasitas perlu lebih kecil.");
            }

            $baris = KapasitasTanggal::query()->whereDate('tanggal', $tgl->toDateString())->lockForUpdate()->first();
            $data = ['maks' => $maks, 'catatan' => filled($catatan) ? trim($catatan) : null, 'diatur_oleh' => $admin->id];

            if ($baris) {
                $baris->update($data);

                return $baris;
            }

            return KapasitasTanggal::create(['tanggal' => $tgl->toDateString()] + $data);
        });
    }

    /** Hapus pengecualian: tanggal kembali memakai kapasitas bawaan. */
    public function hapus(KapasitasTanggal $kapasitas): void
    {
        DB::transaction(function () use ($kapasitas) {
            $this->aturan->kunci();
            KapasitasTanggal::query()->whereKey($kapasitas->id)->delete();
        });
    }

    /**
     * Rincian keterisian satu tanggal (untuk kartu di detail pesanan).
     *
     * @return array{tanggal: Carbon, maks: int, bawaan: int, khusus: bool, catatan: ?string, terpakai: int, sisa: int, soft_lock: int, terkunci: int, lainnya: int}
     */
    public function rincianTanggal(string|\DateTimeInterface $tgl): array
    {
        $t = $this->aturan->tanggal($tgl);
        $khusus = $this->aturan->kapasitasKhusus($t);
        $maks = $khusus ? (int) $khusus->maks : $this->aturan->maksPerTanggal();

        $dasar = fn () => Pemesanan::query()->padaTanggal($t)->menempatiKuota();
        $terpakai = $dasar()->count();
        $soft = $dasar()->sedangSoftLock()->count();
        $terkunci = $dasar()->sudahTerkunci()->count();

        return [
            'tanggal' => $t, 'maks' => $maks, 'bawaan' => $this->aturan->maksPerTanggal(),
            'khusus' => $khusus !== null, 'catatan' => $khusus?->catatan,
            'terpakai' => $terpakai, 'sisa' => max(0, $maks - $terpakai),
            'soft_lock' => $soft, 'terkunci' => $terkunci, 'lainnya' => max(0, $terpakai - $soft - $terkunci),
        ];
    }

    /**
     * Keterisian semua tanggal mendatang (mulai hari ini menurut WIB) yang sudah punya pesanan ATAU kapasitas khusus, urut tanggal.
     * Pemanggil sebaiknya melepas soft-lock kedaluwarsa lebih dulu (PelepasanKedaluwarsaService::lepasSemua()).
     *
     * @return list<array{tanggal: Carbon, maks: int, bawaan: int, khusus: ?KapasitasTanggal, terpakai: int, sisa: int, soft_lock: int, terkunci: int, lainnya: int}>
     */
    public function daftarKeterisian(int $hari = 365): array
    {
        $dari = $this->aturan->hariIni();
        $sampai = $dari->copy()->addDays($hari);

        // Hitungan per tanggal dengan satu query per jenis (tidak per baris).
        $hitung = fn (?string $scope = null): array => Pemesanan::query()->menempatiKuota()
            ->whereDate('tanggal_acara', '>=', $dari->toDateString())
            ->whereDate('tanggal_acara', '<=', $sampai->toDateString())
            ->when($scope, fn ($q) => $q->{$scope}())
            ->selectRaw('DATE(tanggal_acara) as tgl, COUNT(*) as jumlah')
            ->groupBy('tgl')
            ->pluck('jumlah', 'tgl')
            ->mapWithKeys(fn ($n, $t) => [substr((string) $t, 0, 10) => (int) $n])
            ->all();

        $terpakai = $hitung();
        $soft = $hitung('sedangSoftLock');
        $terkunci = $hitung('sudahTerkunci');
        $khusus = KapasitasTanggal::query()
            ->whereDate('tanggal', '>=', $dari->toDateString())
            ->whereDate('tanggal', '<=', $sampai->toDateString())
            ->get()->keyBy(fn (KapasitasTanggal $k) => $k->tanggal->toDateString());

        $tanggal = array_unique(array_merge(array_keys($terpakai), $khusus->keys()->all()));
        sort($tanggal);

        $bawaan = $this->aturan->maksPerTanggal();

        return array_map(function (string $t) use ($terpakai, $soft, $terkunci, $khusus, $bawaan) {
            $k = $khusus->get($t);
            $maks = $k ? (int) $k->maks : $bawaan;
            $n = $terpakai[$t] ?? 0;
            $s = $soft[$t] ?? 0;
            $h = $terkunci[$t] ?? 0;

            return [
                'tanggal' => $this->aturan->tanggal($t), 'maks' => $maks, 'bawaan' => $bawaan, 'khusus' => $k,
                'terpakai' => $n, 'sisa' => max(0, $maks - $n),
                'soft_lock' => $s, 'terkunci' => $h, 'lainnya' => max(0, $n - $s - $h),
            ];
        }, $tanggal);
    }

    private function galat(string $kolom, string $pesan): ValidationException
    {
        return ValidationException::withMessages([$kolom => $pesan]);
    }
}
