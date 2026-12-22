<?php

namespace App\Services;

use App\Models\{NotifikasiPesanan, Pembayaran, Pemesanan, RiwayatPembayaran, TransaksiPembayaran, WebhookLog};
use App\Services\Gateway\{GatewayPembayaranInterface, HasilPemrosesan, NotifikasiGateway, PayloadNotifikasiTidakValid, SignatureTidakValid};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Satu-satunya jalur dari notifikasi (webhook) gateway menjadi pembayaran. Berlaku sama untuk gateway mana pun
 * (FakeGateway sekarang, Midtrans sandbox kelak) karena gateway sudah menerjemahkan notifikasinya ke NotifikasiGateway.
 *
 *  - prosesWebhook() : verifikasi signature (di gateway), catat ke webhook_log, lalu proses().
 *  - proses()        : aturan bisnis di dalam satu transaksi dengan kunci baris.
 *
 * Aturan (cermin KonfirmasiPembayaranService, tanpa verifikasi admin karena gateway sendiri yang menjamin dana masuk):
 *  - IDEMPOTEN: transaksi yang sudah Dibayar, Perlu Ditinjau, atau Dikembalikan tidak pernah membuat pembayaran lagi, juga bila admin sudah
 *    menghapus lunak pembayarannya (kunci ada di transaksi_pembayaran, bukan di pembayaran);
 *  - urutan kunci sama dengan PelepasanKedaluwarsaService: sentinel pemesanan (AturanPemesananService::kunci()) -> baris pesanan ->
 *    baris transaksi, jadi webhook dan pelepasan soft-lock tidak saling menimpa: pembayaran tercatat lebih dulu = pesanan terkunci
 *    keras dan tidak dilepas; dilepas lebih dulu = dana ditandai "Perlu Ditinjau", tidak diterima diam-diam dan tidak dibuang;
 *  - notifikasi "berhasil" hanya diterima otomatis bila: pesanan ada dan tidak Dibatalkan, harga sudah final (bukan "perlu penawaran"),
 *    nominal dibayar = nominal ditagih, dibayar sebelum kedaluwarsa_pada, dan nominal itu masih cocok dengan tagihan pesanan saat
 *    ini (tidak melebihi sisa; DP minimal kekurangan DP; pelunasan tepat sebesar sisa). Selain itu: "Perlu Ditinjau" + notifikasi admin;
 *  - galat tak terduga membatalkan transaksi dan dilempar ulang (webhook menjawab 5xx, gateway mengulang).
 */
class PembayaranGatewayService
{
    public function __construct(
        private AturanPemesananService $aturan,
        private NotifikasiService $notifikasi,
    ) {}

    /**
     * Titik masuk webhook: verifikasi, catat, proses. Tidak pernah melempar karena notifikasi palsu atau rusak
     * (hasilnya SIGNATURE_SALAH / PAYLOAD_TIDAK_VALID); hanya galat tak terduga yang dilempar ulang.
     *
     * @param  array<string, string|array<int, string>>  $header
     */
    public function prosesWebhook(GatewayPembayaranInterface $gateway, string $bodyMentah, array $header): HasilPemrosesan
    {
        $log = WebhookLog::create([
            'gateway' => $gateway->nama(),
            'payload' => Str::limit($bodyMentah, 60000, ''),
            'hasil' => 'diproses',
        ]);

        try {
            try {
                $n = $gateway->verifikasiNotifikasi($bodyMentah, $header);
            } catch (SignatureTidakValid $e) {
                return $this->akhiri($log, new HasilPemrosesan(HasilPemrosesan::SIGNATURE_SALAH, catatan: 'Signature tidak valid.'), false);
            } catch (PayloadNotifikasiTidakValid $e) {
                return $this->akhiri($log, new HasilPemrosesan(HasilPemrosesan::PAYLOAD_TIDAK_VALID, catatan: $e->getMessage()), true);
            }

            $log->id_transaksi_gateway = Str::limit($n->idTransaksi, 80, '');

            return $this->akhiri($log, $this->proses($n), true);
        } catch (Throwable $e) {
            $log->update(['hasil' => 'galat', 'catatan' => Str::limit($e->getMessage(), 250, '')]);
            throw $e;
        }
    }

    /** Terapkan satu notifikasi yang sudah terverifikasi. Aman dipanggil berulang (idempoten). */
    public function proses(NotifikasiGateway $n): HasilPemrosesan
    {
        $hasil = DB::transaction(function () use ($n) {
            $this->aturan->kunci();

            $awal = $this->cari($n);
            if (! $awal) {
                return new HasilPemrosesan(HasilPemrosesan::TIDAK_DIKENAL, catatan: "Tidak ada transaksi yang cocok dengan order {$n->orderId}.");
            }

            // Baris pesanan dikunci lebih dulu (sama dengan pelepasan soft-lock), baru baris transaksi; keduanya dibaca ulang setelah terkunci.
            $p = Pemesanan::withTrashed()->whereKey($awal->pemesanan_id)->lockForUpdate()->firstOrFail();
            $t = TransaksiPembayaran::whereKey($awal->id)->lockForUpdate()->firstOrFail();

            return $this->terapkan($n, $t, $p);
        });

        $this->beritahu($hasil);

        return $hasil;
    }

    /** Transaksi yang dimaksud notifikasi. Null bila tidak ada, atau bila id transaksi, order, dan driver tidak konsisten. */
    private function cari(NotifikasiGateway $n): ?TransaksiPembayaran
    {
        $t = TransaksiPembayaran::where('id_transaksi_gateway', $n->idTransaksi)->first()
            ?? TransaksiPembayaran::where('order_id', $n->orderId)->first();

        if (! $t || $t->gateway !== $n->gateway || $t->order_id !== $n->orderId) {
            return null;
        }
        if ($t->id_transaksi_gateway !== null && $t->id_transaksi_gateway !== $n->idTransaksi) {
            return null;
        }

        return $t;
    }

    private function terapkan(NotifikasiGateway $n, TransaksiPembayaran $t, Pemesanan $p): HasilPemrosesan
    {
        // Sudah final: notifikasi ulang (atau yang datang terlambat/berlawanan) tidak mengubah apa pun. Dikembalikan juga final: tanpa
        // ini, webhook "berhasil" yang diulang akan menghidupkan lagi transaksi yang dananya sudah dikembalikan admin.
        if (in_array($t->status, [TransaksiPembayaran::DIBAYAR, TransaksiPembayaran::PERLU_DITINJAU, TransaksiPembayaran::DIKEMBALIKAN], true)) {
            return new HasilPemrosesan(HasilPemrosesan::DUPLIKAT, $t, catatan: "Transaksi sudah berstatus {$t->status}.", pemesanan: $p);
        }

        if ($n->status === NotifikasiGateway::MENUNGGU) {
            return new HasilPemrosesan(HasilPemrosesan::MENUNGGU, $t, pemesanan: $p);
        }

        if ($n->status !== NotifikasiGateway::BERHASIL) {
            if ($t->status !== TransaksiPembayaran::MENUNGGU) {
                return new HasilPemrosesan(HasilPemrosesan::DUPLIKAT, $t, catatan: "Transaksi sudah berstatus {$t->status}.", pemesanan: $p);
            }

            $kedaluwarsa = $n->status === NotifikasiGateway::KEDALUWARSA;
            $t->update([
                'status' => $kedaluwarsa ? TransaksiPembayaran::KEDALUWARSA : TransaksiPembayaran::DIBATALKAN,
                'payload_terakhir' => $n->payload,
            ]);

            return new HasilPemrosesan($kedaluwarsa ? HasilPemrosesan::KEDALUWARSA : HasilPemrosesan::DIBATALKAN, $t, pemesanan: $p);
        }

        // Berhasil: dana sudah masuk di gateway.
        // Alasan yang paling spesifik lebih dulu (pesanan batal, perlu penawaran, nominal, dst.). Status VA yang sudah ditutup (kedaluwarsa
        // atau dibatalkan, mis. oleh pelepasan soft-lock) baru menjadi alasan bila semua pemeriksaan lain lolos.
        $alasan = $this->alasanTinjau($n, $t, $p)
            ?? ($t->status !== TransaksiPembayaran::MENUNGGU ? "Pembayaran masuk untuk VA yang sudah berstatus {$t->status}." : null);

        if ($alasan !== null) {
            $t->update([
                'status' => TransaksiPembayaran::PERLU_DITINJAU,
                'catatan_tinjau' => Str::limit($alasan, 255, ''),
                'dibayar_pada' => $n->dibayarPada ?? now(),
                'payload_terakhir' => $n->payload,
            ]);

            return new HasilPemrosesan(HasilPemrosesan::DITINJAU, $t, catatan: $alasan, pemesanan: $p);
        }

        $dibayar = $n->dibayarPada ?? now();
        $data = [
            'jenis_pembayaran' => $t->jenis,
            'metode_bayar' => 'Transfer',
            'kanal' => Pembayaran::KANAL_VA_DINAMIS,
            'referensi' => Str::limit((string) ($t->nomor_va ?? $t->order_id), 60, ''),
            'nominal' => (int) $t->nominal,
            'tanggal_bayar' => $dibayar->copy()->timezone(AturanPemesananService::ZONA)->toDateString(),
            'catatan' => Str::limit("Otomatis dari gateway {$t->gateway}, order {$t->order_id}", 255, ''),
        ];

        $bayar = $p->pembayaran()->create($data);     // admin_id kosong: dicatat sistem, bukan admin
        $p->refreshPembayaran();
        $dikonfirmasi = $p->wasChanged('status_pemesanan');

        RiwayatPembayaran::create([
            'pembayaran_id' => $bayar->id, 'pemesanan_id' => $p->id, 'admin_id' => null, 'sumber' => 'gateway',
            'aksi' => RiwayatPembayaran::DICATAT, 'data_lama' => null, 'data_baru' => $data,
            'alasan' => Str::limit("Diterima otomatis dari gateway {$t->gateway} (transaksi #{$t->id}, order {$t->order_id})", 255, ''),
        ]);

        $t->update([
            'status' => TransaksiPembayaran::DIBAYAR, 'dibayar_pada' => $dibayar, 'pembayaran_id' => $bayar->id,
            'catatan_tinjau' => null, 'payload_terakhir' => $n->payload,
        ]);

        return new HasilPemrosesan(HasilPemrosesan::DITERIMA, $t, $bayar, pemesanan: $p, pesananDikonfirmasi: $dikonfirmasi);
    }

    /**
     * Alasan notifikasi "berhasil" TIDAK boleh diterima otomatis, atau null bila semua pemeriksaan lolos.
     * Dipanggil dengan pesanan dan transaksi yang sudah dikunci.
     */
    private function alasanTinjau(NotifikasiGateway $n, TransaksiPembayaran $t, Pemesanan $p): ?string
    {
        if ($p->trashed()) {
            return 'Pesanan sudah dihapus dari sistem, padahal pembayaran masuk.';
        }
        if ($p->status_pemesanan === 'Dibatalkan') {
            return 'Pesanan sudah dibatalkan (mis. batas waktu DP berakhir) padahal pembayaran masuk. Tentukan pengembalian dana atau pulihkan pesanan.';
        }
        if ($p->menungguHarga()) {
            return 'Pesanan masih menunggu penetapan harga, padahal pembayaran masuk.';
        }
        if (! in_array($t->jenis, TransaksiPembayaran::JENIS, true)) {
            return "Jenis tagihan '{$t->jenis}' tidak dikenal.";
        }

        $nominal = (int) $t->nominal;
        if ($n->nominal !== $nominal) {
            return 'Nominal dibayar ' . rupiah($n->nominal) . ' tidak sama dengan nominal ditagih ' . rupiah($nominal) . '.';
        }

        $dibayar = $n->dibayarPada ?? now();
        if ($t->kedaluwarsa_pada !== null && $dibayar->gt($t->kedaluwarsa_pada)) {
            return 'Pembayaran masuk setelah VA kedaluwarsa (' . $t->kedaluwarsa_pada->copy()->timezone(AturanPemesananService::ZONA)->format('d-m-Y H:i') . ' WIB).';
        }

        $sisa = $p->sisa();
        if ($sisa <= 0) {
            return 'Pesanan sudah lunas, tidak ada tagihan tersisa.';
        }
        if ($nominal > $sisa) {
            return 'Nominal ' . rupiah($nominal) . ' melebihi sisa tagihan saat ini (' . rupiah($sisa) . '); total pesanan atau pembayaran lain sudah berubah.';
        }

        if ($t->jenis === 'DP') {
            $kurang = max(0, $p->dpTarget() - $p->terbayar());
            if ($kurang <= 0) {
                return 'DP pesanan sudah terpenuhi oleh pembayaran lain.';
            }
            if ($nominal < $kurang) {
                return 'Nominal DP ' . rupiah($nominal) . ' kurang dari kekurangan DP saat ini (' . rupiah($kurang) . '); total pesanan sudah berubah.';
            }
        } elseif ($nominal !== $sisa) {
            return 'Nominal pelunasan ' . rupiah($nominal) . ' tidak sama dengan sisa tagihan saat ini (' . rupiah($sisa) . ').';
        }

        return null;
    }

    /** Notifikasi in-app SESUDAH transaksi selesai; kegagalannya hanya dilaporkan dan tidak pernah membatalkan pemrosesan. */
    private function beritahu(HasilPemrosesan $h): void
    {
        if (! $h->pemesanan || ! $h->transaksi) {
            return;
        }

        try {
            if ($h->kode === HasilPemrosesan::DITERIMA) {
                $this->notifikasi->pembayaranDicatat($h->pemesanan, (int) $h->transaksi->nominal, $h->pesananDikonfirmasi);
            } elseif ($h->kode === HasilPemrosesan::DITINJAU) {
                $this->notifikasi->untukAdmin(
                    $h->pemesanan, NotifikasiPesanan::JENIS_PEMBAYARAN, 'Pembayaran gateway perlu ditinjau',
                    "Pesanan {$h->pemesanan->kode}, order {$h->transaksi->order_id}: " . $h->catatan,
                    route('admin.pemesanan.show', $h->pemesanan, false),
                    null,
                    "gateway-tinjau:{$h->transaksi->id}",
                );
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function akhiri(WebhookLog $log, HasilPemrosesan $h, ?bool $signatureValid): HasilPemrosesan
    {
        $log->update([
            'signature_valid' => $signatureValid,
            'hasil' => $h->kode,
            'transaksi_pembayaran_id' => $h->transaksi?->id,
            'catatan' => $h->catatan !== null ? Str::limit($h->catatan, 255, '') : null,
        ]);

        return $h;
    }
}
