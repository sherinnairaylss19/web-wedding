<?php

namespace App\Services;

use App\Models\{MilestonePesanan, Pelanggan, Pemesanan};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pembatalan mandiri oleh pelanggan (tahap 5C-Client). Satu-satunya tempat aturan kelayakan dan penerapan pembatalan,
 * dipakai bersama oleh halaman status (menampilkan form atau penjelasan) dan oleh aksi pembatalan itu sendiri.
 *
 * Aturan kelayakan (angka di config ikes.pemesanan):
 *
 *  - pemilik pesanan yang login (dicek di StorePembatalanPemesananRequest::authorize() dan ulang di batalkan());
 *  - status masih berjalan (Menunggu Konfirmasi / Dikonfirmasi), bukan Selesai atau Dibatalkan;
 *  - tidak ada pengajuan reschedule berstatus Menunggu;
 *  - tanggal acara masih paling cepat pembatalan_h_min hari lagi (WIB), bawaan 14 (H-14), batas inklusif;
 *  - persiapan belum berjalan: tidak ada tahapan checklist yang sudah selesai SESUDAH tahap awal. Tahap awal = pembatalan_tahap_awal
 *    tahapan pertama menurut urutan (bawaan 2: "Pesanan diterima" dan "Pesanan dikonfirmasi tim", keduanya administrasi, bukan
 *    persiapan). Dihitung menurut posisi, bukan judul, karena admin bisa menambah, mengubah, atau menghapus tahapan.
 *
 * batalkan() mengubah status menjadi Dibatalkan dan mencatat alasan, waktu, serta pelakunya dalam satu transaksi. Kuota tanggal
 * terlepas dengan sendirinya: pesanan Dibatalkan tidak lagi dihitung (Pemesanan::scopeMenempatiKuota), jadi tidak ada penghitung
 * yang perlu dikurangi. dana_batal sengaja TIDAK diisi: perlakuan dana yang sudah dibayar (hangus / dikeluarkan / dikembalikan)
 * adalah keputusan admin, yang tetap bisa menetapkannya lewat panel.
 *
 * Urutan kunci sama dengan PengajuanRescheduleService::ajukan() dan setujui(): sentinel pemesanan (AturanPemesananService::kunci())
 * lebih dulu, lalu baris pesanan. Sentinel membuat pembatalan, pengajuan, dan persetujuan reschedule diproses satu per satu, jadi
 * tidak ada pengajuan yang menyelinap masuk di antara pengecekan dan penyimpanan. Admin yang menyentuh checklist mengunci baris
 * pesanan lebih dulu (Admin\MilestonePesananController), sama seperti di sini, jadi tahapan tidak berubah di tengah pengecekan.
 */
class PembatalanMandiriService
{
    public const ALASAN_MIN = 10;
    public const ALASAN_MAKS = 500;

    public function __construct(private AturanPemesananService $aturan) {}

    public function hMin(): int { return max(0, (int) config('ikes.pemesanan.pembatalan_h_min', 14)); }

    /** Jumlah tahapan pertama yang dianggap tahap awal (minimal 1: "Pesanan diterima" selalu bukan persiapan). */
    public function tahapAwal(): int { return max(1, (int) config('ikes.pemesanan.pembatalan_tahap_awal', 2)); }

    /**
     * Alasan pesanan ini belum/tidak dapat dibatalkan sendiri oleh pelanggan, atau null bila layak. Hanya membaca data:
     * dipakai UI untuk menampilkan form atau penjelasan, dan dipanggil ulang di dalam batalkan() setelah baris dikunci.
     */
    public function alasanTidakBisa(Pemesanan $p): ?string
    {
        if (! $p->masihBerjalan()) {
            return 'Pesanan ini sudah ' . ($p->status_pemesanan === 'Dibatalkan' ? 'dibatalkan' : 'selesai') . ', sehingga tidak dapat dibatalkan lagi.';
        }

        if ($p->pengajuanReschedule()->menunggu()->exists()) {
            return 'Masih ada pengajuan reschedule yang menunggu tanggapan tim kami. Pesanan dapat dibatalkan setelah pengajuan tersebut diproses; bila perlu cepat, hubungi kami lewat WhatsApp.';
        }

        $batas = $this->aturan->tanggal($p->tanggal_acara)->subDays($this->hMin());
        if ($this->aturan->hariIni()->gt($batas)) {
            return 'Pembatalan mandiri hanya dapat dilakukan paling lambat H-' . $this->hMin() . ' sebelum acara (batas ' . tgl_long($batas) . '). Jadwal Anda sudah terlalu dekat, silakan hubungi admin kami lewat WhatsApp untuk berkoordinasi.';
        }

        if ($tahap = $this->tahapPersiapanSelesai($p)) {
            return 'Persiapan acara Anda sudah berjalan (tahap "' . $tahap->judul . '" telah selesai), sehingga pesanan tidak dapat dibatalkan sendiri. Silakan berkoordinasi dengan admin kami lewat WhatsApp.';
        }

        return null;
    }

    /** Tahapan pertama yang sudah selesai di luar tahap awal (tanda persiapan sudah berjalan), atau null. */
    private function tahapPersiapanSelesai(Pemesanan $p): ?MilestonePesanan
    {
        return $p->milestone()->get()->slice($this->tahapAwal())->firstWhere('selesai', true);
    }

    /**
     * Batalkan pesanan. Kepemilikan dan kelayakan dicek ulang di sini (setelah baris dikunci), jadi service ini aman dipanggil
     * dari mana pun. Melempar ValidationException dengan kunci 'pembatalan' (kelayakan) atau 'alasan_batal' (alasan), dan
     * 403 bila pelanggan bukan pemilik. Pembatalan kedua pada pesanan yang sama ditolak (status sudah Dibatalkan).
     */
    public function batalkan(Pemesanan $pemesanan, Pelanggan $pelanggan, string $alasan): Pemesanan
    {
        return DB::transaction(function () use ($pemesanan, $pelanggan, $alasan) {
            $this->aturan->kunci();
            $p = Pemesanan::whereKey($pemesanan->id)->lockForUpdate()->firstOrFail();
            abort_unless($p->milikPelanggan($pelanggan->id), 403);

            $alasan = trim($alasan);
            $panjang = mb_strlen($alasan);
            if ($panjang < self::ALASAN_MIN || $panjang > self::ALASAN_MAKS) {
                throw ValidationException::withMessages([
                    'alasan_batal' => 'Alasan pembatalan harus diisi antara ' . self::ALASAN_MIN . ' dan ' . self::ALASAN_MAKS . ' karakter.',
                ]);
            }

            if ($galat = $this->alasanTidakBisa($p)) {
                throw ValidationException::withMessages(['pembatalan' => $galat]);
            }

            $p->update([
                'status_pemesanan' => 'Dibatalkan',
                'alasan_batal' => $alasan,
                'dibatalkan_pada' => now(),
                'dibatalkan_oleh' => Pemesanan::DIBATALKAN_PELANGGAN,
                // Perlakuan dana tetap keputusan admin: NULL dibaca sebagai "dikeluarkan" sampai admin menetapkannya.
                'dana_batal' => null,
            ]);

            return $p;
        });
    }
}
