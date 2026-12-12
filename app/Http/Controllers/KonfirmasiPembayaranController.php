<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreKonfirmasiPembayaranRequest;
use App\Services\{KonfirmasiPembayaranService, NotifikasiService, WhatsAppService};

/**
 * Pelanggan mengirim konfirmasi pembayaran (bukti transfer) untuk pesanannya. Rute ada di balik middleware 'pelanggan'
 * (tamu diarahkan ke /masuk); kepemilikan pesanan dicek di StoreKonfirmasiPembayaranRequest::authorize() dan sekali lagi
 * di KonfirmasiPembayaranService::kirim(). Konfirmasi belum dihitung sebagai pembayaran sampai admin menerimanya.
 */
class KonfirmasiPembayaranController extends Controller
{
    public function store(StoreKonfirmasiPembayaranRequest $request, KonfirmasiPembayaranService $layanan, WhatsAppService $wa, NotifikasiService $notifikasi)
    {
        $p = $request->pemesanan();
        $k = $layanan->kirim($p, $request->user('pelanggan'), $request->validated(), $request->file('bukti_transfer'));

        // Notifikasi in-app untuk admin (5E); kegagalan hanya dilaporkan, tidak menggagalkan pengiriman.
        $notifikasi->buktiPembayaranBaru($p, $k);

        // Notifikasi owner (opsional, hanya bila FONNTE_TOKEN diisi); kegagalan tidak menggagalkan pengiriman.
        if ($wa->gatewayTersedia()) {
            $p->loadMissing('klien');
            $wa->kirim(config('ikes.wa_number'), "*Konfirmasi Pembayaran Baru - Ike's Gallery*\n\n"
                . "Kode: {$p->kode}\nNama: {$p->klien->nama}\n"
                . "Jenis: {$k->jenis_pembayaran}\nKanal: {$k->kanal}\n"
                . 'Nominal: ' . rupiah($k->nominal) . "\nTanggal Bayar: " . tgl_long($k->tanggal_bayar)
                . ($k->referensi ? "\nReferensi: {$k->referensi}" : '')
                . "\n\nMohon diverifikasi di panel admin.");
        }

        return redirect()->route('pemesanan.status', $p)
            ->with('ok', 'Konfirmasi pembayaran terkirim dan menunggu verifikasi admin. Status pembayaran akan diperbarui setelah diverifikasi.');
    }
}
