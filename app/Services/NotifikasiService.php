<?php

namespace App\Services;

use App\Models\{DiskusiPesanan, KonfirmasiPembayaran, MilestonePesanan, NotifikasiPesanan, Pemesanan, PengajuanReschedule, TransaksiPembayaran};
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pusat notifikasi in-app (tahap 5E): satu-satunya tempat notifikasi dibuat, dihitung, dan ditandai dibaca.
 *
 * Prinsip:
 *  - Pembuatan notifikasi TIDAK PERNAH menggagalkan proses utama. Setiap metode peristiwa dan penyimpanannya dibungkus try/catch;
 *    kegagalan hanya dilaporkan ke log (report()) dan metode mengembalikan null. Penyimpanan memakai transaksi bersarang
 *    (savepoint), jadi galat basis data di sini tidak merusak transaksi pemanggil bila ada.
 *  - Pemanggil memanggil metode peristiwa SESUDAH aksi utamanya berhasil (di controller, atau di service setelah transaksinya
 *    selesai), jadi notifikasi tidak pernah muncul untuk aksi yang gagal.
 *  - Pelanggan hanya menerima notifikasi untuk pesanan yang tertaut ke akunnya (pelanggan_id); pesanan lama tanpa akun tidak
 *    punya penerima sehingga tidak dibuatkan notifikasi pelanggan. Kotak masuk admin bersifat bersama (admin_id NULL).
 *  - Teks hanya berisi data mentah; escaping dilakukan saat ditampilkan ({{ }} di view), jadi isi pesan pelanggan tidak pernah
 *    dicetak sebagai HTML.
 *  - URL tujuan berupa path relatif di dalam aplikasi.
 */
class NotifikasiService
{
    public const JUDUL_MAKS = 150;
    public const PESAN_MAKS = 500;

    /* =====================================================================
     *  PEMBUATAN (dasar)
     * ===================================================================== */

    /** Notifikasi untuk pelanggan pemilik pesanan. Null bila pesanan tanpa akun, gagal disimpan, atau $kunciUnik sudah pernah dipakai. */
    public function untukPelanggan(Pemesanan $p, string $jenis, string $judul, string $pesan, ?string $url = null, ?string $kunciUnik = null): ?NotifikasiPesanan
    {
        if ($p->pelanggan_id === null) {
            return null;
        }

        return $this->simpan([
            'tipe_penerima' => NotifikasiPesanan::TIPE_PELANGGAN, 'pelanggan_id' => $p->pelanggan_id, 'pemesanan_id' => $p->id,
        ], $jenis, $judul, $pesan, $url, $kunciUnik);
    }

    /** Notifikasi untuk admin (kotak masuk bersama, atau satu admin bila $adminId diisi). */
    public function untukAdmin(Pemesanan $p, string $jenis, string $judul, string $pesan, ?string $url = null, ?int $adminId = null, ?string $kunciUnik = null): ?NotifikasiPesanan
    {
        return $this->simpan([
            'tipe_penerima' => NotifikasiPesanan::TIPE_ADMIN, 'admin_id' => $adminId, 'pemesanan_id' => $p->id,
        ], $jenis, $judul, $pesan, $url, $kunciUnik);
    }

    /** @param array<string, mixed> $penerima */
    private function simpan(array $penerima, string $jenis, string $judul, string $pesan, ?string $url, ?string $kunciUnik): ?NotifikasiPesanan
    {
        try {
            // Transaksi bersarang = savepoint: bila insert gagal, hanya bagian ini yang dibatalkan, bukan transaksi pemanggil.
            return DB::transaction(fn () => NotifikasiPesanan::create($penerima + [
                'jenis' => $jenis,
                'judul' => Str::limit($judul, self::JUDUL_MAKS, '…'),
                'pesan' => Str::limit($pesan, self::PESAN_MAKS, '…'),
                'url' => $url !== null ? Str::limit($url, 255, '') : null,
                'kunci_unik' => $kunciUnik,
            ]));
        } catch (UniqueConstraintViolationException) {
            return null;   // penanda anti-duplikasi sudah ada: bukan galat
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Jalankan pembuatan notifikasi dengan pengaman: galat apa pun (mis. relasi tidak terbaca) dilaporkan, bukan dilempar. */
    private function aman(callable $buat): ?NotifikasiPesanan
    {
        try {
            return $buat();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /* =====================================================================
     *  MEMBACA DAN MENANDAI
     * ===================================================================== */

    public function jumlahBelumDibacaPelanggan(int|string|null $pelangganId): int
    {
        if ($pelangganId === null) {
            return 0;
        }

        try {
            return NotifikasiPesanan::untukPelanggan($pelangganId)->belumDibaca()->count();
        } catch (Throwable) {
            return 0;   // lencana di layout tidak boleh merusak halaman (mis. tabel belum dimigrasi)
        }
    }

    public function jumlahBelumDibacaAdmin(int|string|null $adminId = null): int
    {
        try {
            return NotifikasiPesanan::untukAdmin($adminId)->belumDibaca()->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /** Tandai satu notifikasi dibaca. Hanya yang masih belum dibaca yang disentuh, jadi waktu baca pertama tidak tertimpa. */
    public function tandaiDibaca(NotifikasiPesanan $n): void
    {
        NotifikasiPesanan::whereKey($n->id)->whereNull('dibaca_pada')->update(['dibaca_pada' => now()]);
        $n->refresh();
    }

    /** Tandai semua notifikasi milik satu pelanggan dibaca. Mengembalikan jumlah yang berubah. */
    public function tandaiSemuaPelangganDibaca(int|string $pelangganId): int
    {
        return NotifikasiPesanan::untukPelanggan($pelangganId)->belumDibaca()->update(['dibaca_pada' => now()]);
    }

    /** Tandai semua notifikasi di kotak masuk admin dibaca. Mengembalikan jumlah yang berubah. */
    public function tandaiSemuaAdminDibaca(int|string|null $adminId = null): int
    {
        return NotifikasiPesanan::untukAdmin($adminId)->belumDibaca()->update(['dibaca_pada' => now()]);
    }

    /* =====================================================================
     *  PERISTIWA (teks dan tujuan notifikasi)
     * ===================================================================== */

    /** Tujuan pelanggan: halaman status pesanan (path relatif). */
    private function urlPelanggan(Pemesanan $p, ?string $anchor = null): string
    {
        return route('pemesanan.status', ['pemesanan' => $p->kode], false) . ($anchor ? '#' . $anchor : '');
    }

    /** Tujuan admin: halaman detail pesanan (path relatif). */
    private function urlAdmin(Pemesanan $p, ?string $anchor = null): string
    {
        return route('admin.pemesanan.show', ['pemesanan' => $p->kode], false) . ($anchor ? '#' . $anchor : '');
    }

    private function namaKlien(Pemesanan $p): string
    {
        $p->loadMissing('klien');

        return $p->klien?->nama ?? 'Pelanggan';
    }

    /** Pesanan baru dibuat pelanggan -> admin. */
    public function pesananBaru(Pemesanan $p): ?NotifikasiPesanan
    {
        return $this->aman(fn () => $this->untukAdmin(
            $p, NotifikasiPesanan::JENIS_PESANAN_BARU, 'Pesanan baru masuk',
            $this->namaKlien($p) . " membuat pesanan {$p->kode} untuk acara " . tgl($p->tanggal_acara) . '. Estimasi ' . rupiah($p->total_biaya) . '.'
                . ($p->menungguHarga() ? ' Perlu penawaran: benefit diubah, tetapkan harganya.' : ''),
            $this->urlAdmin($p),
        ));
    }

    /** Admin menetapkan harga pesanan yang tadinya perlu penawaran -> pelanggan. */
    public function hargaDitetapkan(Pemesanan $p): ?NotifikasiPesanan
    {
        return $this->aman(function () use ($p) {
            $pesan = "Total pesanan {$p->kode} sudah ditetapkan: " . rupiah($p->total_biaya) . '.';
            if ($p->status_pemesanan === 'Dikonfirmasi') {
                $pesan .= ' Pesanan Anda sudah dikonfirmasi.';
            } elseif ($p->status_pembayaran !== 'Lunas') {
                $pesan .= ' DP ' . rupiah($p->dpTarget()) . ' sudah bisa dibayar.';
                if ($p->dalamSoftLock()) {
                    $pesan .= ' Batasnya ' . $p->soft_lock_sampai->copy()->timezone('Asia/Jakarta')->translatedFormat('j F Y, H:i') . ' WIB.';
                }
            }

            return $this->untukPelanggan($p, NotifikasiPesanan::JENIS_STATUS, 'Harga pesanan sudah ditetapkan', $pesan, $this->urlPelanggan($p));
        });
    }

    /** Bukti pembayaran baru dari pelanggan -> admin (perlu diverifikasi). */
    public function buktiPembayaranBaru(Pemesanan $p, KonfirmasiPembayaran $k): ?NotifikasiPesanan
    {
        return $this->aman(fn () => $this->untukAdmin(
            $p, NotifikasiPesanan::JENIS_PEMBAYARAN, 'Bukti pembayaran menunggu verifikasi',
            $this->namaKlien($p) . " mengirim konfirmasi {$k->jenis_pembayaran} " . rupiah($k->nominal) . " untuk pesanan {$p->kode}. Mohon diverifikasi.",
            $this->urlAdmin($p),
        ));
    }

    /** Pesan baru di Diskusi Pesanan dari pelanggan -> admin. */
    public function diskusiDariPelanggan(Pemesanan $p, DiskusiPesanan $d): ?NotifikasiPesanan
    {
        return $this->aman(fn () => $this->untukAdmin(
            $p, NotifikasiPesanan::JENIS_DISKUSI, 'Pesan baru dari pelanggan',
            $this->namaKlien($p) . " ({$p->kode}): " . Str::limit($d->isi, 200, '…'),
            $this->urlAdmin($p, 'diskusi-pesanan'),
        ));
    }

    /** Balasan admin di Diskusi Pesanan -> pelanggan. */
    public function diskusiDariAdmin(Pemesanan $p, DiskusiPesanan $d): ?NotifikasiPesanan
    {
        return $this->aman(fn () => $this->untukPelanggan(
            $p, NotifikasiPesanan::JENIS_DISKUSI, "Balasan baru dari tim Ike's Gallery",
            "Pesanan {$p->kode}: " . Str::limit($d->isi, 200, '…'),
            $this->urlPelanggan($p, 'diskusi-pesanan'),
        ));
    }

    /** Pengajuan reschedule baru dari pelanggan -> admin. */
    public function rescheduleDiajukan(Pemesanan $p, PengajuanReschedule $r): ?NotifikasiPesanan
    {
        return $this->aman(fn () => $this->untukAdmin(
            $p, NotifikasiPesanan::JENIS_RESCHEDULE, 'Pengajuan reschedule baru',
            $this->namaKlien($p) . " ({$p->kode}) meminta pindah tanggal acara dari " . tgl($r->tanggal_lama) . ' ke ' . tgl($r->tanggal_baru) . '. Mohon ditinjau.',
            $this->urlAdmin($p, 'pengajuan-reschedule'),
        ));
    }

    /** Pengajuan reschedule disetujui / ditolak admin -> pelanggan. Hasilnya dibaca dari status pengajuan. */
    public function rescheduleDiproses(Pemesanan $p, PengajuanReschedule $r): ?NotifikasiPesanan
    {
        return $this->aman(function () use ($p, $r) {
            $disetujui = $r->status === PengajuanReschedule::DISETUJUI;
            $catatan = filled($r->catatan_admin) ? ' Catatan tim: ' . $r->catatan_admin : '';

            return $this->untukPelanggan(
                $p, NotifikasiPesanan::JENIS_RESCHEDULE,
                $disetujui ? 'Pengajuan reschedule disetujui' : 'Pengajuan reschedule ditolak',
                $disetujui
                    ? "Tanggal acara pesanan {$p->kode} dipindahkan ke " . tgl_long($r->tanggal_baru) . '.' . $catatan
                    : "Pengajuan pindah tanggal untuk pesanan {$p->kode} belum dapat disetujui. Tanggal acara tetap " . tgl_long($r->tanggal_lama) . '.' . $catatan,
                $this->urlPelanggan($p, 'ajukan-reschedule'),
            );
        });
    }

    /** Pelanggan membatalkan pesanannya sendiri -> admin. */
    public function pembatalanMandiri(Pemesanan $p): ?NotifikasiPesanan
    {
        return $this->aman(fn () => $this->untukAdmin(
            $p, NotifikasiPesanan::JENIS_PEMBATALAN, 'Pesanan dibatalkan pelanggan',
            $this->namaKlien($p) . " membatalkan pesanan {$p->kode}. Alasan: " . Str::limit((string) $p->alasan_batal, 250, '…') . ' Tetapkan perlakuan dana bila sudah ada pembayaran.',
            $this->urlAdmin($p),
        ));
    }

    /** Pesanan belum bayar dilepas otomatis (soft-lock berakhir) -> pelanggan. */
    public function pesananDilepasOtomatis(Pemesanan $p): ?NotifikasiPesanan
    {
        return $this->aman(fn () => $this->untukPelanggan(
            $p, NotifikasiPesanan::JENIS_AUTO_RELEASE, 'Pesanan dibatalkan otomatis',
            "Batas waktu pembayaran DP untuk pesanan {$p->kode} terlewati, sehingga tanggal acara dilepas. Anda dapat membuat pemesanan baru kapan saja.",
            $this->urlPelanggan($p),
        ));
    }

    /** Admin mengubah status pesanan (konfirmasi, selesai, batal, dll.) -> pelanggan. */
    public function statusPesananDiubah(Pemesanan $p): ?NotifikasiPesanan
    {
        return $this->aman(function () use ($p) {
            [$judul, $isi] = match ($p->status_pemesanan) {
                'Dikonfirmasi' => ['Pesanan dikonfirmasi', "Pesanan {$p->kode} telah dikonfirmasi tim Ike's Gallery."],
                'Selesai' => ['Pesanan selesai', "Pesanan {$p->kode} telah selesai. Terima kasih sudah mempercayakan acara Anda kepada kami."],
                'Dibatalkan' => ['Pesanan dibatalkan', "Pesanan {$p->kode} dibatalkan oleh admin." . (filled($p->alasan_batal) ? ' Alasan: ' . $p->alasan_batal : '')],
                default => ['Status pesanan diperbarui', "Status pesanan {$p->kode} kini: {$p->status_pemesanan}."],
            };

            return $this->untukPelanggan($p, NotifikasiPesanan::JENIS_STATUS, $judul, $isi, $this->urlPelanggan($p));
        });
    }

    /** Admin mencatat pembayaran langsung (tunai / transfer) -> pelanggan. */
    public function pembayaranDicatat(Pemesanan $p, int $nominal, bool $pesananDikonfirmasi): ?NotifikasiPesanan
    {
        return $this->aman(fn () => $this->untukPelanggan(
            $p, NotifikasiPesanan::JENIS_PEMBAYARAN, 'Pembayaran dicatat',
            'Pembayaran ' . rupiah($nominal) . " untuk pesanan {$p->kode} telah dicatat. Status pembayaran: {$p->status_pembayaran}."
                . ($pesananDikonfirmasi ? ' Pesanan Anda otomatis dikonfirmasi.' : ''),
            $this->urlPelanggan($p),
        ));
    }

    /** Admin menandai dana VA otomatis (yang tadinya Perlu Ditinjau) sudah dikembalikan ke pelanggan -> pelanggan. Tanpa catatan internal admin. */
    public function danaGatewayDikembalikan(Pemesanan $p, TransaksiPembayaran $t): ?NotifikasiPesanan
    {
        return $this->aman(fn () => $this->untukPelanggan(
            $p, NotifikasiPesanan::JENIS_PEMBAYARAN, 'Dana pembayaran dikembalikan',
            'Pembayaran ' . rupiah((int) $t->nominal) . " lewat Virtual Account untuk pesanan {$p->kode} sudah dikembalikan kepada Anda"
                . ($t->tanggal_dikembalikan ? ' pada ' . tgl($t->tanggal_dikembalikan) : '') . '.',
            $this->urlPelanggan($p),
        ));
    }

    /** Admin menerima / menolak bukti pembayaran pelanggan -> pelanggan. */
    public function pembayaranDiverifikasi(Pemesanan $p, KonfirmasiPembayaran $k, bool $diterima, bool $pesananDikonfirmasi = false): ?NotifikasiPesanan
    {
        return $this->aman(function () use ($p, $k, $diterima, $pesananDikonfirmasi) {
            if ($diterima) {
                return $this->untukPelanggan(
                    $p, NotifikasiPesanan::JENIS_PEMBAYARAN, 'Pembayaran diterima',
                    "Pembayaran {$k->jenis_pembayaran} " . rupiah($k->nominal) . " untuk pesanan {$p->kode} telah diverifikasi. Status pembayaran: {$p->status_pembayaran}."
                        . ($pesananDikonfirmasi ? ' Pesanan Anda otomatis dikonfirmasi.' : ''),
                    $this->urlPelanggan($p),
                );
            }

            return $this->untukPelanggan(
                $p, NotifikasiPesanan::JENIS_PEMBAYARAN, 'Bukti pembayaran ditolak',
                "Bukti pembayaran untuk pesanan {$p->kode} belum dapat diterima. Alasan: " . Str::limit((string) $k->alasan_tolak, 250, '…') . ' Silakan kirim konfirmasi yang baru.',
                $this->urlPelanggan($p),
            );
        });
    }

    /** Admin memperbarui checklist kesiapan acara ($aksi: 'selesai' atau 'catatan') -> pelanggan. */
    public function milestoneDiperbarui(Pemesanan $p, MilestonePesanan $m, string $aksi): ?NotifikasiPesanan
    {
        return $this->aman(fn () => $this->untukPelanggan(
            $p, NotifikasiPesanan::JENIS_MILESTONE,
            $aksi === 'selesai' ? 'Tahapan persiapan selesai' : 'Catatan tahapan diperbarui',
            $aksi === 'selesai'
                ? "Tahapan \"{$m->judul}\" untuk pesanan {$p->kode} sudah selesai."
                : "Catatan pada tahapan \"{$m->judul}\" (pesanan {$p->kode}): " . Str::limit((string) $m->catatan, 250, '…'),
            $this->urlPelanggan($p),
        ));
    }

    /**
     * Pengingat tenggat soft-lock DP -> pelanggan. Dikirim paling banyak SEKALI untuk satu pesanan dan satu tenggat:
     * kunci_unik memuat id pesanan dan tenggatnya, dan kolomnya unik, sehingga pemanggilan ulang (cron berjalan lagi) menghasilkan null.
     */
    public function pengingatSoftLock(Pemesanan $p): ?NotifikasiPesanan
    {
        return $this->aman(function () use ($p) {
            if ($p->soft_lock_sampai === null) {
                return null;
            }

            $batas = $p->soft_lock_sampai->copy()->timezone('Asia/Jakarta')->translatedFormat('l, j F Y, H:i') . ' WIB';

            return $this->untukPelanggan(
                $p, NotifikasiPesanan::JENIS_PENGINGAT, 'Segera bayar DP pesanan Anda',
                "Slot tanggal acara pesanan {$p->kode} ditahan sampai {$batas}. Kirim bukti pembayaran DP sebelum batas itu agar pesanan tidak dibatalkan otomatis.",
                $this->urlPelanggan($p),
                "soft-lock:{$p->id}:{$p->soft_lock_sampai->timestamp}",
            );
        });
    }
}
