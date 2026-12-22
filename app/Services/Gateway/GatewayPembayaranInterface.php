<?php

namespace App\Services\Gateway;

use App\Models\TransaksiPembayaran;

/**
 * Kontrak gateway pembayaran (Virtual Account dinamis). Implementasi: FakeGateway (lokal/tes/demo offline) dan, pada
 * langkah berikutnya, SandboxGateway (Midtrans sandbox). Dipilih lewat config pembayaran.gateway.driver (.env PEMBAYARAN_GATEWAY).
 *
 * Gateway HANYA berurusan dengan dunia luar: menerbitkan/membatalkan VA dan memeriksa serta menerjemahkan notifikasi masuk ke
 * NotifikasiGateway. Semua aturan bisnis (nominal, DP, soft-lock, perlu penawaran, idempotensi) ada di PembayaranGatewayService,
 * jadi berlaku sama untuk gateway mana pun.
 */
interface GatewayPembayaranInterface
{
    /** Nama driver; disimpan di transaksi_pembayaran.gateway dan webhook_log.gateway (maks. 20 karakter). */
    public function nama(): string;

    /**
     * Terbitkan VA untuk transaksi yang SUDAH tersimpan (punya id, order_id, bank, nominal, kedaluwarsa_pada).
     * Pemanggil menyimpan nomor VA dan id transaksi gateway dari hasilnya.
     */
    public function buatVa(TransaksiPembayaran $transaksi): HasilBuatVa;

    /** Batalkan VA yang masih menunggu (mis. total pesanan berubah atau soft-lock berakhir). Tidak melempar bila VA sudah tidak aktif. */
    public function batalkanVa(TransaksiPembayaran $transaksi): void;

    /**
     * Periksa keaslian notifikasi dari isi MENTAH permintaan dan header-nya, lalu terjemahkan ke NotifikasiGateway.
     *
     * @param  array<string, string|array<int, string>>  $header  nama header apa pun hurufnya (dinormalkan oleh implementasi)
     *
     * @throws SignatureTidakValid           bila tanda tangan hilang atau tidak cocok
     * @throws PayloadNotifikasiTidakValid   bila tanda tangan sah tetapi isinya tidak dapat dipahami
     */
    public function verifikasiNotifikasi(string $bodyMentah, array $header): NotifikasiGateway;
}
