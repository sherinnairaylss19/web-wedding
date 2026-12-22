<?php

namespace App\Services;

use App\Models\{KonfirmasiPembayaran, Pemesanan, TransaksiPembayaran};
use App\Services\Gateway\GatewayPembayaranInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Menerbitkan dan membatalkan tagihan Virtual Account dinamis (tabel transaksi_pembayaran) lewat gateway terpilih.
 * Pembayarannya sendiri masuk lewat webhook (PembayaranGatewayService); layanan ini hanya mengurus tagihannya.
 *
 * Aturan penerbitan (buat), semuanya dicek SETELAH baris pesanan dikunci:
 *  - pesanan masih berjalan (bukan Dibatalkan/Selesai) dan harganya final (bukan "perlu penawaran");
 *  - ada yang ditagih: DP = kekurangan DP; Pelunasan = sisa tagihan; tidak ada konfirmasi manual yang masih menunggu admin;
 *  - batas bayar (kedaluwarsa_pada) belum lewat. Selama pesanan masih menunggu DP (belum ada pembayaran), VA jenis apa pun dibatasi sampai
 *    soft_lock_sampai, jadi VA tidak pernah memperpanjang penahanan slot melewati tenggat DP; selain itu selama lama soft-lock;
 *  - SATU transaksi aktif per pesanan: permintaan yang sama dengan VA yang masih berlaku memakai VA itu (klik ganda aman), selain itu
 *    semua VA Menunggu lain pada pesanan itu dibatalkan setelah yang baru berhasil terbit.
 *
 * Penguncian: hanya baris pesanan (tanpa sentinel AturanPemesananService::kunci()), supaya panggilan gateway yang lambat tidak menahan
 * pesanan lain. Tidak ada siklus dengan webhook (sentinel -> pesanan -> transaksi) maupun pelepasan soft-lock (sentinel -> pesanan).
 *
 * Pembatalan otomatis saat total pesanan berubah atau pesanan dibatalkan dilakukan oleh event model Pemesanan::booted() lewat
 * batalkanAktifPesanan(), jadi berlaku untuk semua jalur (ubahRincian admin, pembatalan, pelepasan otomatis), bukan hanya satu controller.
 * Kegagalan memanggil gateway saat membatalkan hanya dilaporkan: status lokal tetap diubah, dan bila dana tetap masuk pada VA yang
 * dibatalkan, webhook menandainya Perlu Ditinjau (tidak diterima diam-diam).
 */
class VirtualAccountDinamisService
{
    public function __construct(private AturanPemesananService $aturan) {}

    /**
     * Apakah gateway VA aktif dan dapat dimuat (driver bukan 'off' dan konfigurasinya lengkap). Dipakai halaman status pelanggan untuk
     * menyembunyikan tombol "Buat VA otomatis" bila gateway nonaktif (bawaan produksi). Tidak memanggil jaringan.
     */
    public function tersedia(): bool
    {
        return $this->gatewayAtauNull() !== null;
    }

    /**
     * Terbitkan (atau pakai ulang) VA untuk pesanan. Pesan galat ditulis untuk ditampilkan ke pelanggan, kunci galatnya 'va'.
     *
     * @throws ValidationException bila pesanan tidak dapat ditagih lewat VA, gateway nonaktif, atau gateway gagal menerbitkan
     */
    public function buat(Pemesanan $pemesanan, string $jenis, string $bank = 'BCA'): TransaksiPembayaran
    {
        if (! in_array($jenis, TransaksiPembayaran::JENIS, true)) {
            throw ValidationException::withMessages(['va' => "Jenis tagihan harus 'DP' atau 'Pelunasan'."]);
        }
        $bank = Str::upper(trim($bank));
        if (! preg_match('/^[A-Z0-9 ]{2,20}$/', $bank)) {
            throw ValidationException::withMessages(['va' => 'Bank untuk Virtual Account tidak valid.']);
        }

        try {
            $gateway = app(GatewayPembayaranInterface::class);
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['va' => 'Pembayaran Virtual Account otomatis belum diaktifkan.']);
        }

        return DB::transaction(function () use ($pemesanan, $jenis, $bank, $gateway) {
            $p = Pemesanan::whereKey($pemesanan->id)->lockForUpdate()->firstOrFail();

            if (! $p->masihBerjalan()) {
                throw ValidationException::withMessages(['va' => "Pesanan berstatus {$p->status_pemesanan} tidak dapat menerima pembayaran."]);
            }
            if ($p->menungguHarga()) {
                throw ValidationException::withMessages(['va' => Pemesanan::PESAN_MENUNGGU_HARGA]);
            }
            if ($p->sisa() <= 0) {
                throw ValidationException::withMessages(['va' => 'Pesanan ini sudah lunas.']);
            }

            $nominal = $this->nominalTagihan($p, $jenis);
            if ($nominal <= 0) {
                throw ValidationException::withMessages(['va' => 'DP pesanan ini sudah terpenuhi.']);
            }
            if ($p->konfirmasiPembayaran()->where('status', KonfirmasiPembayaran::MENUNGGU)->exists()) {
                throw ValidationException::withMessages(['va' => 'Masih ada konfirmasi pembayaran yang menunggu verifikasi admin.']);
            }

            // Soft-lock yang sudah lewat (dan belum terkunci keras, mis. oleh VA aktif atau pembayaran) berarti pesanan tinggal menunggu dilepas
            // otomatis: tidak boleh diberi VA baru untuk jenis tagihan apa pun.
            if ($p->soft_lock_sampai !== null && $p->soft_lock_sampai->lessThanOrEqualTo(now()) && ! $p->terkunciKeras()) {
                throw ValidationException::withMessages(['va' => 'Batas waktu pembayaran sudah berakhir.']);
            }

            $kedaluwarsa = $this->kedaluwarsaPada($p);
            if ($kedaluwarsa->lessThanOrEqualTo(now())) {
                throw ValidationException::withMessages(['va' => 'Batas waktu pembayaran sudah berakhir.']);
            }

            $aktif = TransaksiPembayaran::where('pemesanan_id', $p->id)->where('status', TransaksiPembayaran::MENUNGGU)
                ->orderByDesc('id')->lockForUpdate()->get();

            $cocok = $aktif->first(fn (TransaksiPembayaran $t) => $t->jenis === $jenis && (int) $t->nominal === $nominal
                && $t->bank === $bank && $t->nomor_va !== null && ! $t->sudahKedaluwarsa());
            if ($cocok) {
                return $cocok;
            }

            $t = TransaksiPembayaran::create([
                'pemesanan_id' => $p->id, 'jenis' => $jenis, 'nominal' => $nominal, 'bank' => $bank, 'gateway' => $gateway->nama(),
                'order_id' => $this->orderIdBaru($p, $jenis), 'status' => TransaksiPembayaran::MENUNGGU, 'kedaluwarsa_pada' => $kedaluwarsa,
            ]);

            try {
                $va = $gateway->buatVa($t);
            } catch (Throwable $e) {
                report($e);
                // Melempar membatalkan transaksi database: baris baru tidak tersimpan dan VA lama tidak ikut dibatalkan.
                throw ValidationException::withMessages(['va' => 'Virtual Account belum dapat diterbitkan saat ini. Coba lagi beberapa saat lagi.']);
            }
            $t->update(['nomor_va' => $va->nomorVa, 'id_transaksi_gateway' => $va->idTransaksiGateway]);

            // Yang baru sudah terbit: baru sekarang VA lama (jenis atau nominal lain) ditutup, sehingga hanya satu yang aktif.
            foreach ($aktif as $lama) {
                $this->tutup($lama, $gateway);
            }

            return $t;
        });
    }

    /** Batalkan satu VA yang masih menunggu. False bila sudah bukan Menunggu (mis. baru saja dibayar lewat webhook). */
    public function batalkan(TransaksiPembayaran $transaksi): bool
    {
        return DB::transaction(function () use ($transaksi) {
            // Urutan kunci sama dengan webhook (pesanan, lalu transaksi), jadi pembatalan dan pembayaran bersamaan tidak saling menimpa.
            Pemesanan::withTrashed()->whereKey($transaksi->pemesanan_id)->lockForUpdate()->first();
            $baru = TransaksiPembayaran::whereKey($transaksi->id)->lockForUpdate()->first();
            if (! $baru || $baru->status !== TransaksiPembayaran::MENUNGGU) {
                return false;
            }

            $this->tutup($baru, $this->gatewayAtauNull());

            return true;
        });
    }

    /**
     * Tutup semua VA yang masih menunggu untuk satu pesanan. Dipanggil event Pemesanan::booted() saat total berubah atau pesanan
     * dibatalkan, jadi tidak boleh melempar: tanpa VA aktif tidak menyentuh gateway sama sekali (aman walau PEMBAYARAN_GATEWAY=off).
     *
     * @return int jumlah VA yang ditutup
     */
    public function batalkanAktifPesanan(Pemesanan $pemesanan): int
    {
        return DB::transaction(function () use ($pemesanan) {
            $aktif = TransaksiPembayaran::where('pemesanan_id', $pemesanan->id)->where('status', TransaksiPembayaran::MENUNGGU)->lockForUpdate()->get();
            if ($aktif->isEmpty()) {
                return 0;
            }

            $gateway = $this->gatewayAtauNull();
            foreach ($aktif as $t) {
                $this->tutup($t, $gateway);
            }

            return $aktif->count();
        });
    }

    /** VA yang masih bisa dibayar untuk pesanan ini (Menunggu dan belum kedaluwarsa), yang terbaru. */
    public function aktifUntuk(Pemesanan $pemesanan): ?TransaksiPembayaran
    {
        return TransaksiPembayaran::where('pemesanan_id', $pemesanan->id)->aktif()->orderByDesc('id')->first();
    }

    /** Nominal tagihan menurut kondisi pesanan sekarang: DP = kekurangan DP (maksimal sisa); Pelunasan = sisa tagihan. */
    public function nominalTagihan(Pemesanan $p, string $jenis): int
    {
        return $jenis === 'DP'
            ? min(max(0, $p->dpTarget() - $p->terbayar()), $p->sisa())
            : $p->sisa();
    }

    /**
     * Batas akhir VA. Pesanan yang masih menunggu DP (Menunggu Konfirmasi, belum ada pembayaran) dan punya soft_lock_sampai: VA jenis apa pun
     * berakhir tepat pada tenggat itu, supaya VA tidak memperpanjang penahanan slot (pelunasan penuh di muka pun tidak boleh melewatinya).
     * Selain itu (sudah ada pembayaran, sudah dikonfirmasi, atau tanpa soft-lock): selama lama soft-lock, 24 jam bila soft-lock nonaktif.
     */
    public function kedaluwarsaPada(Pemesanan $p): Carbon
    {
        if ($p->soft_lock_sampai !== null && $p->status_pemesanan === 'Menunggu Konfirmasi' && $p->status_pembayaran === 'Belum Bayar') {
            return $p->soft_lock_sampai->copy();
        }

        $jam = $this->aturan->softLockJam();

        return now()->addHours($jam > 0 ? $jam : 24);
    }

    /** IKG-2026-001-DP-1 / IKG-2026-001-LUNAS-1: urutan naik sampai belum dipakai (order_id unik di database). */
    public function orderIdBaru(Pemesanan $p, string $jenis): string
    {
        $kode = $jenis === 'DP' ? 'DP' : 'LUNAS';
        $n = TransaksiPembayaran::where('pemesanan_id', $p->id)->where('jenis', $jenis)->count() + 1;
        while (TransaksiPembayaran::where('order_id', "{$p->kode}-{$kode}-{$n}")->exists()) {
            $n++;
        }

        return "{$p->kode}-{$kode}-{$n}";
    }

    /** VA yang sudah melewati kedaluwarsa_pada ditandai Kedaluwarsa (gateway tidak perlu dihubungi); selain itu Dibatalkan di kedua sisi. */
    private function tutup(TransaksiPembayaran $t, ?GatewayPembayaranInterface $gateway): void
    {
        $kedaluwarsa = $t->sudahKedaluwarsa();
        $t->update(['status' => $kedaluwarsa ? TransaksiPembayaran::KEDALUWARSA : TransaksiPembayaran::DIBATALKAN]);

        if (! $kedaluwarsa && $gateway) {
            try {
                $gateway->batalkanVa($t);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Gateway aktif, atau null bila nonaktif/tidak tersedia (pembatalan tetap berjalan secara lokal). */
    private function gatewayAtauNull(): ?GatewayPembayaranInterface
    {
        try {
            return app(GatewayPembayaranInterface::class);
        } catch (Throwable) {
            return null;
        }
    }
}
