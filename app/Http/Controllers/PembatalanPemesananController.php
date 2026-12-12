<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePembatalanPemesananRequest;
use App\Services\{NotifikasiService, PembatalanMandiriService, WhatsAppService};

/**
 * Pelanggan membatalkan pesanannya sendiri. Rute ada di balik middleware 'pelanggan' (tamu diarahkan ke /masuk); kepemilikan
 * dicek di StorePembatalanPemesananRequest::authorize() dan sekali lagi di PembatalanMandiriService::batalkan(). Seluruh
 * aturan kelayakan (H-14, status, reschedule menunggu, persiapan berjalan) ada di service itu.
 */
class PembatalanPemesananController extends Controller
{
    public function store(StorePembatalanPemesananRequest $request, PembatalanMandiriService $layanan, WhatsAppService $wa, NotifikasiService $notifikasi)
    {
        $p = $layanan->batalkan($request->pemesanan(), $request->user('pelanggan'), $request->validated()['alasan_batal']);

        // Notifikasi in-app untuk admin (5E); kegagalan hanya dilaporkan, tidak menggagalkan pembatalan.
        $notifikasi->pembatalanMandiri($p);

        // Notifikasi owner (opsional, hanya bila FONNTE_TOKEN diisi); kegagalan tidak menggagalkan pembatalan.
        if ($wa->gatewayTersedia()) {
            $p->loadMissing('klien');
            $wa->kirim(config('ikes.wa_number'), "*Pesanan Dibatalkan Pelanggan - Ike's Gallery*\n\n"
                . "Kode: {$p->kode}\nNama: {$p->klien->nama}\n"
                . 'Tanggal Acara: ' . tgl_long($p->tanggal_acara) . "\n"
                . "Alasan: {$p->alasan_batal}\n\n"
                . 'Tanggal acara sudah dilepas dari kuota. Mohon tetapkan perlakuan dana bila pesanan ini sudah ada pembayaran.');
        }

        return redirect()->to(route('pemesanan.status', $p) . '#batalkan-pesanan')
            ->with('ok', 'Pesanan Anda berhasil dibatalkan dan tanggal acara telah dilepas. Untuk pertanyaan seputar dana yang sudah dibayarkan, hubungi kami lewat WhatsApp.');
    }
}
