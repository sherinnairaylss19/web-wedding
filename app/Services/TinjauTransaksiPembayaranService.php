<?php

namespace App\Services;

use App\Models\{Admin, Pembayaran, Pemesanan, RiwayatPembayaran, TransaksiPembayaran};
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tindak lanjut admin atas transaksi VA berstatus "Perlu Ditinjau" (dana sudah masuk di gateway tetapi tidak diterima otomatis oleh
 * PembayaranGatewayService). Dua keputusan, keduanya FINAL dan hanya dari status Perlu Ditinjau:
 *
 *  - terimaManual()        : dana dicatat sebagai pembayaran (kanal "VA Dinamis", admin_id = admin pemutus), status pesanan dihitung ulang,
 *                            jejak audit ditulis, pelanggan diberi tahu. Transaksi menjadi Dibayar. Ditolak (dengan alasan jelas) bila
 *                            pesanan dihapus/dibatalkan, menunggu harga, sudah lunas, atau nominal melebihi sisa tagihan: pada kondisi itu
 *                            mencatat pembayaran akan merusak tagihan, jadi admin harus membereskan pesanannya lebih dulu atau memilih
 *                            "dikembalikan";
 *  - tandaiDikembalikan()  : mencatat bahwa dana sudah dikembalikan ke pelanggan DI LUAR aplikasi (tanggal + referensi wajib). Dana ini tidak
 *                            pernah masuk tabel pembayaran, jadi sengaja tidak menyentuh tabel pengembalian dan laporan keuangan (kalau
 *                            menyentuh, pemasukan bersih akan dikurangi dana yang tidak pernah dihitung sebagai pemasukan).
 *
 * Urutan kunci sama dengan webhook dan pelepasan soft-lock: sentinel pemesanan -> baris pesanan -> baris transaksi, jadi keputusan admin
 * dan webhook yang datang bersamaan tidak saling menimpa. Keputusan dibaca ulang setelah terkunci, sehingga klik ganda (atau dua admin)
 * menghasilkan satu pembayaran saja. Notifikasi dikirim SESUDAH transaksi selesai dan kegagalannya tidak membatalkan keputusan.
 *
 * Galat dilempar sebagai ValidationException berkunci 'transaksi' atau 'tanggal_dikembalikan' (pesan Indonesia untuk admin).
 */
class TinjauTransaksiPembayaranService
{
    public function __construct(
        private AturanPemesananService $aturan,
        private NotifikasiService $notifikasi,
        private VirtualAccountDinamisService $va,
    ) {}

    /**
     * Alasan dana ini TIDAK boleh dicatat sebagai pembayaran, atau null bila boleh. Dipakai layar daftar (menonaktifkan tombol beserta
     * penjelasannya) dan, di dalam transaksi dengan baris terkunci, oleh terimaManual() sebagai penentu sebenarnya.
     */
    public function alasanTidakBisaDiterima(TransaksiPembayaran $t, Pemesanan $p): ?string
    {
        if ($p->trashed()) {
            return 'Pesanan sudah dihapus dari sistem. Tandai dana ini sebagai dikembalikan.';
        }
        if ($p->status_pemesanan === 'Dibatalkan') {
            return 'Pesanan sudah dibatalkan. Pulihkan statusnya lebih dulu lewat "Ubah status" di detail pesanan, atau tandai dana ini sebagai dikembalikan.';
        }
        if ($p->menungguHarga()) {
            return 'Pesanan masih menunggu penetapan harga. Tetapkan harga lebih dulu, atau tandai dana ini sebagai dikembalikan.';
        }

        $sisa = $p->sisa();
        if ($sisa <= 0) {
            return 'Pesanan sudah lunas, tidak ada tagihan tersisa. Tandai dana ini sebagai dikembalikan.';
        }
        if ((int) $t->nominal > $sisa) {
            return 'Nominal ' . rupiah((int) $t->nominal) . ' melebihi sisa tagihan pesanan (' . rupiah($sisa) . '). Tandai dana ini sebagai dikembalikan, atau koreksi pembayaran lain lebih dulu.';
        }

        return null;
    }

    /**
     * Catat dana sebagai pembayaran. Mengembalikan transaksi yang sudah berstatus Dibayar.
     *
     * @throws ValidationException bila transaksi bukan lagi Perlu Ditinjau atau pesanannya tidak dapat menerima pembayaran ini
     */
    public function terimaManual(TransaksiPembayaran $transaksi, Admin $admin, ?string $catatan = null): TransaksiPembayaran
    {
        [$t, $p, $dikonfirmasi] = DB::transaction(function () use ($transaksi, $admin, $catatan) {
            $this->aturan->kunci();
            $p = Pemesanan::withTrashed()->whereKey($transaksi->pemesanan_id)->lockForUpdate()->firstOrFail();
            $t = TransaksiPembayaran::whereKey($transaksi->id)->lockForUpdate()->firstOrFail();

            $this->pastikanMasihDitinjau($t);
            if ($alasan = $this->alasanTidakBisaDiterima($t, $p)) {
                throw ValidationException::withMessages(['transaksi' => $alasan]);
            }

            $dibayar = ($t->dibayar_pada ?? now())->copy();
            $data = [
                'jenis_pembayaran' => $t->jenis,
                'metode_bayar' => 'Transfer',
                'kanal' => Pembayaran::KANAL_VA_DINAMIS,
                'referensi' => Str::limit((string) ($t->nomor_va ?? $t->order_id), 60, ''),
                'nominal' => (int) $t->nominal,
                'tanggal_bayar' => $dibayar->timezone(AturanPemesananService::ZONA)->toDateString(),
                'catatan' => Str::limit("Diterima manual oleh admin setelah ditinjau; gateway {$t->gateway}, order {$t->order_id}", 255, ''),
            ];

            $bayar = $p->pembayaran()->create($data + ['admin_id' => $admin->id]);
            $p->refreshPembayaran();
            $dikonfirmasi = $p->wasChanged('status_pemesanan');

            RiwayatPembayaran::create([
                'pembayaran_id' => $bayar->id, 'pemesanan_id' => $p->id, 'admin_id' => $admin->id, 'sumber' => 'admin',
                'aksi' => RiwayatPembayaran::DICATAT, 'data_lama' => null, 'data_baru' => $data,
                'alasan' => Str::limit(
                    "Dana gateway diterima manual setelah ditinjau (transaksi #{$t->id}, order {$t->order_id})" . (filled($catatan) ? ": {$catatan}" : ''),
                    255, ''
                ),
            ]);

            // catatan_tinjau (alasan awal) sengaja dipertahankan sebagai jejak; keputusan admin dicatat di kolom tersendiri.
            $t->update([
                'status' => TransaksiPembayaran::DIBAYAR, 'pembayaran_id' => $bayar->id,
                'ditinjau_oleh' => $admin->id, 'ditinjau_pada' => now(),
                'catatan_keputusan' => filled($catatan) ? Str::limit($catatan, 255, '') : null,
            ]);

            // Sisa tagihan sudah berubah: VA lain yang masih menunggu memuat nominal lama, jadi ditutup agar tidak berujung di "Perlu Ditinjau" lagi.
            $this->va->batalkanAktifPesanan($p);

            return [$t->refresh(), $p, $dikonfirmasi];
        });

        $this->notifikasi->pembayaranDicatat($p, (int) $t->nominal, $dikonfirmasi);

        return $t;
    }

    /**
     * Catat bahwa dana sudah dikembalikan ke pelanggan di luar aplikasi. $tanggal berformat Y-m-d (WIB), $catatan = referensi pengembalian.
     *
     * @throws ValidationException bila transaksi bukan lagi Perlu Ditinjau atau tanggalnya tidak masuk akal
     */
    public function tandaiDikembalikan(TransaksiPembayaran $transaksi, Admin $admin, string $tanggal, string $catatan): TransaksiPembayaran
    {
        [$t, $p] = DB::transaction(function () use ($transaksi, $admin, $tanggal, $catatan) {
            $this->aturan->kunci();
            $p = Pemesanan::withTrashed()->whereKey($transaksi->pemesanan_id)->lockForUpdate()->firstOrFail();
            $t = TransaksiPembayaran::whereKey($transaksi->id)->lockForUpdate()->firstOrFail();

            $this->pastikanMasihDitinjau($t);

            $tgl = Carbon::createFromFormat('Y-m-d', $tanggal, AturanPemesananService::ZONA)->startOfDay();
            if ($tgl->gt(now(AturanPemesananService::ZONA)->endOfDay())) {
                throw ValidationException::withMessages(['tanggal_dikembalikan' => 'Tanggal pengembalian tidak boleh di masa depan.']);
            }
            if ($t->dibayar_pada !== null && $tgl->lt($t->dibayar_pada->copy()->timezone(AturanPemesananService::ZONA)->startOfDay())) {
                throw ValidationException::withMessages(['tanggal_dikembalikan' => 'Tanggal pengembalian tidak boleh sebelum tanggal dana masuk (' . tgl($t->dibayar_pada) . ').']);
            }

            $t->update([
                'status' => TransaksiPembayaran::DIKEMBALIKAN,
                'ditinjau_oleh' => $admin->id, 'ditinjau_pada' => now(),
                'catatan_keputusan' => Str::limit($catatan, 255, ''),
                'tanggal_dikembalikan' => $tgl->toDateString(),
            ]);

            return [$t->refresh(), $p];
        });

        $this->notifikasi->danaGatewayDikembalikan($p, $t);

        return $t;
    }

    /** Keputusan hanya dari "Perlu Ditinjau"; dibaca dari baris yang sudah terkunci, sehingga klik ganda tidak dua kali berlaku. */
    private function pastikanMasihDitinjau(TransaksiPembayaran $t): void
    {
        if ($t->status !== TransaksiPembayaran::PERLU_DITINJAU) {
            throw ValidationException::withMessages([
                'transaksi' => "Transaksi {$t->order_id} sudah berstatus {$t->status}, tidak ada lagi yang perlu ditinjau.",
            ]);
        }
    }
}
