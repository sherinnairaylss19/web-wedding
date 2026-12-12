<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePengajuanRescheduleRequest;
use App\Services\{EmailAdminService, NotifikasiService, PengajuanRescheduleService, WhatsAppService};

/**
 * Pelanggan mengajukan reschedule untuk pesanannya. Rute ada di balik middleware 'pelanggan' (tamu diarahkan ke /masuk);
 * kepemilikan pesanan dicek di StorePengajuanRescheduleRequest::authorize() dan sekali lagi di
 * PengajuanRescheduleService::ajukan(). Pengajuan tidak mengubah tanggal acara; admin yang memutuskan.
 */
class PengajuanRescheduleController extends Controller
{
    public function store(StorePengajuanRescheduleRequest $request, PengajuanRescheduleService $layanan, WhatsAppService $wa, NotifikasiService $notifikasi, EmailAdminService $email)
    {
        $p = $request->pemesanan();
        $r = $layanan->ajukan($p, $request->user('pelanggan'), $request->validated());

        // Notifikasi in-app untuk admin (5E); kegagalan hanya dilaporkan, tidak menggagalkan pengajuan.
        $notifikasi->rescheduleDiajukan($p, $r);
        $email->rescheduleDiajukan($p, $r);

        // Notifikasi owner (opsional, hanya bila FONNTE_TOKEN diisi); kegagalan tidak menggagalkan pengajuan.
        if ($wa->gatewayTersedia()) {
            $p->loadMissing('klien');
            $wa->kirim(config('ikes.wa_number'), "*Pengajuan Reschedule Baru - Ike's Gallery*\n\n"
                . "Kode: {$p->kode}\nNama: {$p->klien->nama}\n"
                . 'Tanggal Acara Saat Ini: ' . tgl_long($r->tanggal_lama) . "\n"
                . 'Tanggal Baru Diminta: ' . tgl_long($r->tanggal_baru) . "\n"
                . "Alasan: {$r->alasan}\n\nMohon ditinjau.");
        }

        return redirect()->to(route('pemesanan.status', $p) . '#ajukan-reschedule')
            ->with('ok', 'Pengajuan reschedule terkirim dan menunggu tanggapan tim kami. Tanggal acara Anda belum berubah sampai pengajuan disetujui.');
    }
}
