<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{Pemesanan, PengajuanReschedule};
use App\Services\PengajuanRescheduleService;
use Illuminate\Http\Request;

/**
 * Tinjauan pengajuan reschedule dari pelanggan oleh admin (semua rute di balik middleware 'auth' admin: tamu dan akun
 * pelanggan diarahkan ke login admin). Aturan bisnis, penguncian baris, dan transaksi ada di PengajuanRescheduleService;
 * controller ini hanya menjaga kecocokan pesanan-pengajuan, memvalidasi isian, dan membalas ke halaman detail pesanan.
 */
class PengajuanRescheduleController extends Controller
{
    /** Setujui: tanggal acara pesanan pindah ke tanggal yang diajukan dan perubahannya masuk riwayat tanggal. Catatan untuk pelanggan opsional. */
    public function setujui(Request $request, Pemesanan $pemesanan, PengajuanReschedule $pengajuan, PengajuanRescheduleService $layanan)
    {
        abort_unless((int) $pengajuan->pemesanan_id === (int) $pemesanan->id, 404);

        $d = $request->validate(
            ['catatan_admin' => 'nullable|string|max:255'],
            ['catatan_admin.max' => 'Catatan untuk pelanggan maksimal 255 karakter.'],
        );

        $r = $layanan->setujui($pengajuan, $request->user(), $d['catatan_admin'] ?? null);

        return $this->kembali($pemesanan)->with('ok', 'Pengajuan reschedule disetujui. Tanggal acara dipindahkan ke ' . tgl_long($r->tanggal_baru) . '.');
    }

    /** Tolak: alasan wajib (dilihat pelanggan), tanggal acara tidak berubah. */
    public function tolak(Request $request, Pemesanan $pemesanan, PengajuanReschedule $pengajuan, PengajuanRescheduleService $layanan)
    {
        abort_unless((int) $pengajuan->pemesanan_id === (int) $pemesanan->id, 404);

        // Nama field sengaja bukan 'alasan_tolak': kunci itu dipakai kartu Konfirmasi Pembayaran di halaman yang sama,
        // dan galatnya akan ikut tampil di banner kartu tersebut.
        $d = $request->validate(
            ['alasan_penolakan' => 'required|string|min:5|max:255'],
            [
                'alasan_penolakan.required' => 'Alasan penolakan wajib diisi agar pelanggan tahu mengapa jadwalnya tidak dapat dipindah.',
                'alasan_penolakan.min' => 'Alasan penolakan minimal 5 karakter agar jelas bagi pelanggan.',
                'alasan_penolakan.max' => 'Alasan penolakan maksimal 255 karakter.',
            ],
        );

        $layanan->tolak($pengajuan, $request->user(), $d['alasan_penolakan']);

        return $this->kembali($pemesanan)->with('ok', 'Pengajuan reschedule ditolak. Tanggal acara pesanan tidak berubah.');
    }

    /** Kembali ke kartu pengajuan di halaman detail pesanan. */
    private function kembali(Pemesanan $pemesanan)
    {
        return redirect()->to(route('admin.pemesanan.show', $pemesanan) . '#pengajuan-reschedule');
    }
}
