<?php

namespace App\Services\Gateway;

use Illuminate\Support\Carbon;

/**
 * Notifikasi gateway yang sudah diverifikasi dan dinormalkan, sehingga PembayaranGatewayService tidak perlu tahu format payload
 * gateway tertentu. Status gateway apa pun dipetakan ke salah satu dari empat nilai di bawah oleh implementasi gateway.
 */
final class NotifikasiGateway
{
    public const BERHASIL = 'berhasil';       // dana sudah masuk ke VA
    public const MENUNGGU = 'menunggu';       // VA terbit / pembayaran belum selesai (tidak mengubah apa pun)
    public const KEDALUWARSA = 'kedaluwarsa'; // VA melewati batas waktu tanpa pembayaran
    public const DIBATALKAN = 'dibatalkan';   // VA dibatalkan atau pembayaran gagal/ditolak

    public const STATUS = [self::BERHASIL, self::MENUNGGU, self::KEDALUWARSA, self::DIBATALKAN];

    /**
     * @param  array<string, mixed>  $payload  isi notifikasi (tersimpan di transaksi_pembayaran.payload_terakhir)
     */
    public function __construct(
        public readonly string $gateway,
        public readonly string $idTransaksi,
        public readonly string $orderId,
        public readonly string $status,
        public readonly int $nominal,
        public readonly ?Carbon $dibayarPada = null,
        public readonly array $payload = [],
    ) {}
}
