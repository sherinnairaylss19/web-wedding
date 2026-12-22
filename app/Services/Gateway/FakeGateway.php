<?php

namespace App\Services\Gateway;

use App\Models\TransaksiPembayaran;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use LogicException;
use Throwable;

/**
 * Gateway palsu untuk tes, pengembangan, dan demo offline (PEMBAYARAN_GATEWAY=fake). Tidak memakai jaringan sama sekali.
 *
 * Meniru bentuk gateway sungguhan: VA diterbitkan dengan nomor dan id transaksi sendiri, dan notifikasi masuk WAJIB bertanda tangan
 * (HMAC-SHA256 dari isi mentah, header X-Fake-Signature), sehingga jalur verifikasi, idempotensi, dan validasi di
 * PembayaranGatewayService teruji persis seperti dengan gateway sungguhan. Rahasia penanda tangan (config pembayaran.gateway.fake.secret)
 * hanya nilai contoh lokal, BUKAN kredensial. Penggunaan di produksi dicegah oleh AppServiceProvider.
 */
class FakeGateway implements GatewayPembayaranInterface
{
    public const HEADER_SIGNATURE = 'x-fake-signature';

    public function nama(): string
    {
        return 'fake';
    }

    public function buatVa(TransaksiPembayaran $transaksi): HasilBuatVa
    {
        return new HasilBuatVa(
            nomorVa: '8800' . str_pad((string) $transaksi->id, 11, '0', STR_PAD_LEFT),
            idTransaksiGateway: 'FAKE-' . $transaksi->order_id,
            kedaluwarsaPada: $transaksi->kedaluwarsa_pada,
        );
    }

    public function batalkanVa(TransaksiPembayaran $transaksi): void
    {
        // Tidak ada sistem luar yang perlu diberi tahu.
    }

    public function verifikasiNotifikasi(string $bodyMentah, array $header): NotifikasiGateway
    {
        $tanda = $this->ambilHeader($header, self::HEADER_SIGNATURE);
        if ($tanda === null || ! hash_equals($this->tandatangani($bodyMentah), $tanda)) {
            throw new SignatureTidakValid('Signature notifikasi tidak cocok.');
        }

        $d = json_decode($bodyMentah, true);
        if (! is_array($d)) {
            throw new PayloadNotifikasiTidakValid('Isi notifikasi bukan objek JSON.');
        }

        $id = $d['id_transaksi'] ?? null;
        $order = $d['order_id'] ?? null;
        $status = $d['status'] ?? null;
        $nominal = $d['nominal'] ?? null;

        if (! is_string($id) || $id === '' || ! is_string($order) || $order === '') {
            throw new PayloadNotifikasiTidakValid('id_transaksi dan order_id wajib berupa teks.');
        }
        if (! is_string($status) || ! in_array($status, NotifikasiGateway::STATUS, true)) {
            throw new PayloadNotifikasiTidakValid('Status notifikasi tidak dikenal.');
        }
        if (! is_int($nominal) || $nominal < 0) {
            throw new PayloadNotifikasiTidakValid('Nominal wajib berupa bilangan bulat tidak negatif.');
        }

        $dibayar = null;
        if (isset($d['dibayar_pada']) && $d['dibayar_pada'] !== '') {
            try {
                $dibayar = Carbon::parse((string) $d['dibayar_pada']);
            } catch (Throwable) {
                throw new PayloadNotifikasiTidakValid('Format dibayar_pada tidak valid.');
            }
        }

        return new NotifikasiGateway($this->nama(), $id, $order, $status, $nominal, $dibayar, $d);
    }

    /**
     * Susun notifikasi palsu yang sah untuk $transaksi beserta headernya. Dipakai tes dan, nanti, perintah `pembayaran:simulasi`
     * serta tombol simulasi admin; hasilnya masuk lewat jalur yang sama dengan webhook sungguhan (PembayaranGatewayService::prosesWebhook).
     *
     * @return array{body: string, header: array<string, string>}
     */
    public function buatNotifikasiTertandatangani(
        TransaksiPembayaran $transaksi,
        string $status = NotifikasiGateway::BERHASIL,
        ?int $nominal = null,
        ?DateTimeInterface $dibayarPada = null,
    ): array {
        $body = json_encode([
            'id_transaksi' => $transaksi->id_transaksi_gateway ?? ('FAKE-' . $transaksi->order_id),
            'order_id' => $transaksi->order_id,
            'status' => $status,
            'nominal' => $nominal ?? (int) $transaksi->nominal,
            'dibayar_pada' => $status === NotifikasiGateway::BERHASIL
                ? Carbon::instance($dibayarPada ?? now())->toIso8601String()
                : null,
        ], JSON_THROW_ON_ERROR);

        return ['body' => $body, 'header' => [self::HEADER_SIGNATURE => $this->tandatangani($body)]];
    }

    /** HMAC-SHA256 isi mentah dengan rahasia lokal dari config. */
    public function tandatangani(string $bodyMentah): string
    {
        $rahasia = (string) config('pembayaran.gateway.fake.secret');
        if ($rahasia === '') {
            throw new LogicException('pembayaran.gateway.fake.secret kosong; FakeGateway tidak dapat menandatangani notifikasi.');
        }

        return hash_hmac('sha256', $bodyMentah, $rahasia);
    }

    /** @param array<string, string|array<int, string>> $header */
    private function ambilHeader(array $header, string $nama): ?string
    {
        foreach ($header as $kunci => $nilai) {
            if (strtolower((string) $kunci) === $nama) {
                $nilai = is_array($nilai) ? ($nilai[0] ?? null) : $nilai;

                return is_string($nilai) ? $nilai : null;
            }
        }

        return null;
    }
}
