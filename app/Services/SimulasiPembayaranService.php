<?php

namespace App\Services;

use App\Models\{Pemesanan, TransaksiPembayaran};
use App\Services\Gateway\{FakeGateway, HasilPemrosesan, NotifikasiGateway};
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Simulasi pembayaran VA dinamis TANPA jaringan, untuk demo/expo dan fallback offline. Dipakai perintah `pembayaran:simulasi`,
 * DemoPembayaranSeeder, dan (nanti) tombol simulasi di panel admin, supaya ketiganya memakai satu jalur yang sama.
 *
 * Yang disimulasikan hanyalah SISI GATEWAY: tagihan VA diterbitkan FakeGateway, lalu notifikasi bertanda tangan dikirim lewat
 * PembayaranGatewayService::prosesWebhook(), jalur yang sama dengan webhook sungguhan (signature, log, idempotensi, validasi nominal,
 * kedaluwarsa_pada, soft-lock, perlu penawaran). Tidak ada aturan bisnis yang ditiru di sini.
 *
 * Pengaman: hanya jalan bila PEMBAYARAN_GATEWAY=fake DAN APP_ENV local atau testing. Di produksi atau dengan gateway lain, semua
 * pemanggilan ditolak.
 */
class SimulasiPembayaranService
{
    public function __construct(
        private PembayaranGatewayService $pembayaran,
        private VirtualAccountDinamisService $va,
    ) {}

    public function diizinkan(): bool
    {
        return config('pembayaran.gateway.driver') === 'fake' && app()->environment(['local', 'testing']);
    }

    public function pastikanDiizinkan(): void
    {
        if (! $this->diizinkan()) {
            throw new RuntimeException('Simulasi pembayaran hanya boleh dijalankan dengan PEMBAYARAN_GATEWAY=fake dan APP_ENV=local (atau testing). Atur di .env lalu jalankan php artisan config:clear.');
        }
    }

    /**
     * Tagihan VA yang akan "dibayar": tagihan terbaru untuk pesanan dan jenis ini yang berstatus Menunggu atau Kedaluwarsa bila ada
     * (walau kedaluwarsa_pada-nya sudah lewat, dan walau sudah ditandai Kedaluwarsa oleh pelepasan soft-lock, agar skenario pembayaran
     * terlambat dapat diperagakan), selain itu terbitkan yang baru lewat FakeGateway. $baru = true membatalkan semua tagihan Menunggu
     * dengan jenis yang sama lebih dulu.
     *
     * Nominal, kedaluwarsa_pada, dan order_id memakai aturan yang sama dengan alur nyata (VirtualAccountDinamisService): DP = kekurangan DP,
     * Pelunasan = sisa tagihan; VA DP mengikuti soft_lock_sampai pesanan. Berbeda dari alur nyata, simulasi TIDAK menolak pesanan yang
     * dibatalkan atau menunggu harga, supaya jalur pengaman webhook dapat diperagakan (lihat peringatan()).
     *
     * @throws InvalidArgumentException jenis tidak dikenal
     * @throws RuntimeException         tidak ada tagihan (DP sudah terpenuhi / pesanan sudah lunas)
     */
    public function tagihan(Pemesanan $p, string $jenis = 'DP', string $bank = 'BCA', bool $baru = false): TransaksiPembayaran
    {
        if (! in_array($jenis, TransaksiPembayaran::JENIS, true)) {
            throw new InvalidArgumentException("Jenis tagihan harus 'DP' atau 'Pelunasan'.");
        }

        $gateway = app(FakeGateway::class);
        $sejenis = TransaksiPembayaran::where('pemesanan_id', $p->id)->where('jenis', $jenis);

        if ($baru) {
            (clone $sejenis)->where('status', TransaksiPembayaran::MENUNGGU)->get()->each(function (TransaksiPembayaran $t) use ($gateway) {
                $gateway->batalkanVa($t);
                $t->update(['status' => TransaksiPembayaran::DIBATALKAN]);
            });
        } elseif ($ada = (clone $sejenis)->whereIn('status', [TransaksiPembayaran::MENUNGGU, TransaksiPembayaran::KEDALUWARSA])->orderByDesc('id')->first()) {
            return $ada;
        }

        $nominal = $this->nominalTagihan($p, $jenis);
        if ($nominal <= 0) {
            throw new RuntimeException($jenis === 'DP'
                ? 'DP pesanan ini sudah terpenuhi, jadi tidak ada tagihan DP.'
                : 'Pesanan ini sudah lunas, jadi tidak ada tagihan pelunasan.');
        }

        $bank = Str::upper(Str::limit(trim($bank), 20, '')) ?: 'BCA';
        $t = TransaksiPembayaran::create([
            'pemesanan_id' => $p->id, 'jenis' => $jenis, 'nominal' => $nominal, 'bank' => $bank, 'gateway' => $gateway->nama(),
            'order_id' => $this->va->orderIdBaru($p, $jenis), 'status' => TransaksiPembayaran::MENUNGGU,
            'kedaluwarsa_pada' => $this->va->kedaluwarsaPada($p),
        ]);
        $va = $gateway->buatVa($t);
        $t->update(['nomor_va' => $va->nomorVa, 'id_transaksi_gateway' => $va->idTransaksiGateway]);

        return $t;
    }

    /**
     * Terbitkan (atau pakai) tagihan lalu kirim notifikasi gateway palsu yang bertanda tangan.
     *
     * @param  string      $status            salah satu NotifikasiGateway::STATUS
     * @param  int|null    $nominal           nominal yang "dibayar"; null = sama dengan tagihan. Isi nilai lain untuk memperagakan salah nominal.
     * @param  int         $dibayarMenitLalu  waktu bayar = sekian menit yang lalu (untuk memperagakan batas kedaluwarsa_pada / soft-lock)
     * @param  bool        $ulang             kirim notifikasi yang sama dua kali (memperagakan idempotensi)
     * @param  bool        $signatureSalah    kirim dengan tanda tangan palsu (memperagakan penolakan)
     * @return array{transaksi: TransaksiPembayaran, pesanan: Pemesanan, dibuat: bool, peringatan: list<string>, hasil: list<HasilPemrosesan>}
     *
     * @throws RuntimeException         simulasi tidak diizinkan, atau tidak ada tagihan
     * @throws InvalidArgumentException jenis atau status tidak dikenal
     */
    public function simulasikan(
        Pemesanan $p,
        string $jenis = 'DP',
        string $status = NotifikasiGateway::BERHASIL,
        ?int $nominal = null,
        int $dibayarMenitLalu = 0,
        string $bank = 'BCA',
        bool $baru = false,
        bool $ulang = false,
        bool $signatureSalah = false,
    ): array {
        $this->pastikanDiizinkan();

        if (! in_array($status, NotifikasiGateway::STATUS, true)) {
            throw new InvalidArgumentException('Status harus salah satu dari: ' . implode(', ', NotifikasiGateway::STATUS) . '.');
        }

        $t = $this->tagihan($p, $jenis, $bank, $baru);
        $dibuat = $t->wasRecentlyCreated;
        $peringatan = $this->peringatan($p->fresh() ?? $p, $t);

        $gateway = app(FakeGateway::class);
        $n = $gateway->buatNotifikasiTertandatangani($t, $status, $nominal, now()->subMinutes(max(0, $dibayarMenitLalu)));
        if ($signatureSalah) {
            $n['header'] = [FakeGateway::HEADER_SIGNATURE => str_repeat('0', 64)];
        }

        $hasil = [$this->pembayaran->prosesWebhook($gateway, $n['body'], $n['header'])];
        if ($ulang) {
            $hasil[] = $this->pembayaran->prosesWebhook($gateway, $n['body'], $n['header']);
        }

        return [
            'transaksi' => $t->fresh(), 'pesanan' => Pemesanan::withTrashed()->findOrFail($p->id),
            'dibuat' => $dibuat, 'peringatan' => $peringatan, 'hasil' => $hasil,
        ];
    }

    /** Nominal tagihan menurut kondisi pesanan sekarang (aturan yang sama dengan alur nyata). */
    public function nominalTagihan(Pemesanan $p, string $jenis): int
    {
        return $this->va->nominalTagihan($p, $jenis);
    }

    /** Hal yang perlu diketahui penonton: kondisi yang di alur nyata mencegah VA terbit, atau membuat pembayaran ditandai Perlu Ditinjau. */
    private function peringatan(Pemesanan $p, TransaksiPembayaran $t): array
    {
        $daftar = [];
        if ($p->status_pemesanan === 'Dibatalkan') {
            $daftar[] = 'Pesanan sudah dibatalkan. Di alur nyata VA tidak diterbitkan untuk pesanan ini; notifikasi tetap dikirim untuk memperagakan jalur pengaman (dana ditandai Perlu Ditinjau).';
        }
        if ($p->menungguHarga()) {
            $daftar[] = 'Pesanan menunggu penetapan harga (perlu penawaran). Di alur nyata tombol VA tidak tampil dan VA tidak diterbitkan; notifikasi tetap dikirim untuk memperagakan jalur pengaman.';
        }
        if ($t->sudahKedaluwarsa()) {
            $daftar[] = 'VA ini sudah melewati kedaluwarsa_pada (' . $t->kedaluwarsa_pada->copy()->timezone(AturanPemesananService::ZONA)->format('d-m-Y H:i') . ' WIB).';
        }

        return $daftar;
    }

}
