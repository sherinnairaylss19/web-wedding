<?php

namespace App\Services;

use App\Models\{MilestonePesanan, Pemesanan};
use Illuminate\Support\Facades\DB;

/**
 * Checklist kesiapan acara (lini masa status pesanan) untuk pelanggan.
 *
 *  - buatBawaan()   : membuat tahapan awal sesuai kategori layanan pesanan (Wedding / Catering / Campuran). Dipanggil di
 *                     dalam transaksi pembuatan pesanan. Idempoten: pesanan yang sudah punya tahapan tidak disentuh,
 *                     jadi aman dipanggil berulang atau bersamaan.
 *  - untukTampilan(): dipakai halaman status pelanggan. Pesanan lama (dibuat sebelum fitur ini) belum punya baris, jadi
 *                     tahapannya dibuat saat pertama dibuka, dengan keadaan awal mengikuti status pesanan saat itu.
 *                     Kegagalan membuat tahapan tidak boleh merusak halaman: hasilnya cukup "belum ada lini masa".
 *  - ringkasan()    : persentase kesiapan dan daftar tahapan beserta statusnya (Selesai / Berjalan / Menunggu / Dihentikan).
 *
 * Pengelolaan oleh admin (centang selesai, catatan, urutan) bukan bagian service ini; itu dikerjakan di tahap 5F-2.
 */
class MilestonePesananService
{
    public const WEDDING = 'Wedding';
    public const CATERING = 'Catering';
    public const CAMPURAN = 'Campuran';

    /**
     * Tahapan bawaan per kategori. Tahapan 1 (pesanan diterima) dan 2 (dikonfirmasi tim) selalu di urutan paling awal:
     * keadaan awal pesanan lama bergantung pada posisi ini (lihat buatBawaan()).
     */
    public const TAHAPAN = [
        self::WEDDING => [
            'Pesanan diterima',
            'Pesanan dikonfirmasi tim',
            'Konsultasi konsep & tema',
            'Pemilihan dekorasi & rias',
            'Pembayaran lunas',
            'Gladi & technical meeting',
            'Hari acara',
            'Acara selesai',
        ],
        self::CATERING => [
            'Pesanan diterima',
            'Pesanan dikonfirmasi tim',
            'Finalisasi menu & jumlah porsi',
            'Pembayaran lunas',
            'Belanja bahan & persiapan dapur',
            'Pengemasan & penataan hidangan',
            'Pengantaran & penyajian',
            'Acara selesai',
        ],
    ];

    /** Pesanan berisi layanan Wedding dan Catering sekaligus: tahapan Wedding ditambah satu tahapan menu catering. */
    private const TAHAP_CATERING_DI_WEDDING = 'Finalisasi menu & jumlah porsi catering';
    private const POSISI_TAHAP_CATERING = 3; // sisipkan setelah "Konsultasi konsep & tema"

    /** Kategori pesanan dari layanan yang dipesan. Tanpa layanan yang bisa dibaca, dianggap Wedding. */
    public function kategoriPesanan(Pemesanan $p): string
    {
        $p->loadMissing('detail.layanan');
        $kategori = $p->detail->map(fn ($d) => $d->layanan?->kategori)->filter()->unique();

        $wedding = $kategori->contains(self::WEDDING);
        $catering = $kategori->contains(self::CATERING);

        return $wedding && $catering ? self::CAMPURAN : ($catering ? self::CATERING : self::WEDDING);
    }

    /** Daftar judul tahapan bawaan untuk satu kategori (kategori tidak dikenal memakai tahapan Wedding). */
    public function tahapanUntuk(string $kategori): array
    {
        if ($kategori === self::CAMPURAN) {
            $daftar = self::TAHAPAN[self::WEDDING];
            array_splice($daftar, self::POSISI_TAHAP_CATERING, 0, [self::TAHAP_CATERING_DI_WEDDING]);

            return $daftar;
        }

        return self::TAHAPAN[$kategori] ?? self::TAHAPAN[self::WEDDING];
    }

    /**
     * Buat tahapan bawaan bila pesanan belum punya satu pun. Mengembalikan jumlah tahapan yang dibuat (0 bila sudah ada).
     *
     * Keadaan awal: "Pesanan diterima" selalu selesai (pada waktu pesanan dibuat). Untuk pesanan lama, tahapan "dikonfirmasi
     * tim" ikut selesai bila statusnya Dikonfirmasi/Selesai, dan seluruh tahapan selesai bila statusnya Selesai.
     * Baris pesanan dikunci lebih dulu, jadi dua panggilan bersamaan tidak membuat tahapan ganda.
     */
    public function buatBawaan(Pemesanan $pemesanan): int
    {
        return DB::transaction(function () use ($pemesanan) {
            $p = Pemesanan::whereKey($pemesanan->id)->lockForUpdate()->first();
            if (! $p || $p->milestone()->exists()) {
                return 0;
            }

            $judul = $this->tahapanUntuk($this->kategoriPesanan($p));
            $semuaSelesai = $p->status_pemesanan === 'Selesai';
            $dikonfirmasi = in_array($p->status_pemesanan, ['Dikonfirmasi', 'Selesai'], true);

            foreach ($judul as $i => $nama) {
                $selesai = $semuaSelesai || $i === 0 || ($i === 1 && $dikonfirmasi);

                MilestonePesanan::create([
                    'pemesanan_id' => $p->id,
                    'judul' => $nama,
                    'urutan' => $i + 1,
                    'selesai' => $selesai,
                    'selesai_pada' => $selesai ? ($i === 0 ? ($p->created_at ?? now()) : ($p->updated_at ?? now())) : null,
                ]);
            }

            return count($judul);
        });
    }

    /**
     * Ringkasan untuk halaman status. Pesanan lama yang belum punya tahapan dilengkapi lebih dulu (kecuali yang dibatalkan,
     * karena tidak ada lagi persiapan yang perlu dipantau). Tidak pernah melempar galat ke halaman.
     */
    public function untukTampilan(Pemesanan $p): array
    {
        if ($p->status_pemesanan !== 'Dibatalkan') {
            try {
                $this->buatBawaan($p);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $this->ringkasan($p);
    }

    /**
     * Persentase kesiapan dan daftar tahapan. Status tiap tahapan: Selesai; Berjalan untuk tahapan belum selesai yang
     * paling awal; Menunggu untuk sisanya. Pada pesanan yang dibatalkan, tahapan yang belum selesai berstatus Dihentikan.
     * Pesanan tanpa tahapan menghasilkan 'ada' = false (tanpa galat).
     *
     * @return array{ada: bool, persen: int, selesai: int, total: int, tahap: list<array{nomor: int, judul: string, status: string, catatan: ?string, selesai_pada: ?\Carbon\CarbonInterface}>}
     */
    public function ringkasan(Pemesanan $p): array
    {
        $baris = $p->milestone()->get();
        $total = $baris->count();
        $selesai = $baris->where('selesai', true)->count();
        $dibatalkan = $p->status_pemesanan === 'Dibatalkan';
        $berjalanId = $dibatalkan ? null : $baris->firstWhere('selesai', false)?->id;

        return [
            'ada' => $total > 0,
            'persen' => $total > 0 ? (int) round($selesai * 100 / $total) : 0,
            'selesai' => $selesai,
            'total' => $total,
            'tahap' => $baris->values()->map(fn (MilestonePesanan $m, int $i) => [
                'nomor' => $i + 1,
                'judul' => $m->judul,
                'status' => $m->selesai ? 'Selesai' : ($dibatalkan ? 'Dihentikan' : ($m->id === $berjalanId ? 'Berjalan' : 'Menunggu')),
                'catatan' => filled($m->catatan) ? $m->catatan : null,
                'selesai_pada' => $m->selesai ? $m->selesai_pada?->copy()->timezone('Asia/Jakarta') : null,
            ])->all(),
        ];
    }
}
