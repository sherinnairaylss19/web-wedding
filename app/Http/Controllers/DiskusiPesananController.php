<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDiskusiPesananRequest;
use App\Services\{DiskusiPesananService, NotifikasiService, WhatsAppService};
use Illuminate\Support\Str;

/**
 * Pelanggan mengirim pesan di kotak diskusi pesanannya. Rute ada di balik middleware 'pelanggan' (tamu diarahkan ke /masuk);
 * kepemilikan pesanan dicek di StoreDiskusiPesananRequest::authorize() dan sekali lagi di DiskusiPesananService.
 */
class DiskusiPesananController extends Controller
{
    public function store(StoreDiskusiPesananRequest $request, DiskusiPesananService $layanan, WhatsAppService $wa, NotifikasiService $notifikasi)
    {
        $p = $request->pemesanan();
        $pesan = $layanan->kirimDariPelanggan($p, $request->user('pelanggan'), $request->validated('isi_diskusi'));

        // Notifikasi in-app untuk admin (5E); kegagalan hanya dilaporkan, tidak menggagalkan pengiriman pesan.
        $notifikasi->diskusiDariPelanggan($p, $pesan);

        // Notifikasi owner (opsional, hanya bila FONNTE_TOKEN diisi); kegagalan tidak menggagalkan pengiriman pesan.
        if ($wa->gatewayTersedia()) {
            $p->loadMissing('klien');
            $wa->kirim(config('ikes.wa_number'), "*Pesan Baru di Diskusi Pesanan - Ike's Gallery*\n\n"
                . "Kode: {$p->kode}\nNama: {$p->klien->nama}\n"
                . 'Pesan: ' . Str::limit($pesan->isi, 300) . "\n\nBalas lewat panel admin.");
        }

        return redirect()->to(route('pemesanan.status', $p) . '#diskusi-pesanan')
            ->with('ok', 'Pesan terkirim. Tim kami akan membalas di kotak diskusi ini.');
    }
}
