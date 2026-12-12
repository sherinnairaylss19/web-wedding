<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{KonfirmasiPembayaran, Pemesanan};
use App\Services\{KonfirmasiPembayaranService, NotifikasiService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Verifikasi konfirmasi pembayaran oleh admin (semua rute di balik middleware 'auth' admin). Aturan bisnis dan transaksi
 * ada di KonfirmasiPembayaranService; controller ini hanya menjaga kecocokan pesanan-konfirmasi dan membalas.
 */
class KonfirmasiPembayaranController extends Controller
{
    /** Terima: konfirmasi menjadi catatan Pembayaran (Transfer + kanal), status DP/Lunas dihitung ulang. */
    public function terima(Request $request, Pemesanan $pemesanan, KonfirmasiPembayaran $konfirmasi, KonfirmasiPembayaranService $layanan, NotifikasiService $notifikasi)
    {
        abort_unless((int) $konfirmasi->pemesanan_id === (int) $pemesanan->id, 404);

        $p = $layanan->terima($konfirmasi, $request->user());

        // Notifikasi in-app untuk pelanggan (5E); kegagalan hanya dilaporkan, tidak menggagalkan penerimaan.
        $notifikasi->pembayaranDiverifikasi($p, $konfirmasi, true, $p->wasChanged('status_pemesanan'));

        return back()->with('ok', 'Konfirmasi diterima dan dicatat sebagai pembayaran. Status: ' . $p->status_pembayaran . '.'
            . ($p->wasChanged('status_pemesanan') ? ' Pesanan otomatis dikonfirmasi karena DP sudah terpenuhi.' : ''));
    }

    /** Tolak: alasan wajib (dilihat pelanggan), tidak ada pembayaran yang dibuat. */
    public function tolak(Request $request, Pemesanan $pemesanan, KonfirmasiPembayaran $konfirmasi, KonfirmasiPembayaranService $layanan, NotifikasiService $notifikasi)
    {
        abort_unless((int) $konfirmasi->pemesanan_id === (int) $pemesanan->id, 404);

        $d = $request->validate(
            ['alasan_tolak' => 'required|string|max:255'],
            ['alasan_tolak.required' => 'Alasan penolakan wajib diisi agar pelanggan tahu apa yang perlu diperbaiki.'],
        );

        $layanan->tolak($konfirmasi, $request->user(), $d['alasan_tolak']);

        // Notifikasi in-app untuk pelanggan (5E); alasan dibaca dari konfirmasi yang sudah diperbarui. Kegagalan hanya dilaporkan.
        $notifikasi->pembayaranDiverifikasi($pemesanan, $konfirmasi->refresh(), false);

        return back()->with('ok', 'Konfirmasi pembayaran ditolak.');
    }

    /** Tampilkan bukti transfer dari pelanggan (hanya admin login; file disimpan privat, tidak punya URL publik). */
    public function bukti(KonfirmasiPembayaran $konfirmasi)
    {
        $path = $konfirmasi->bukti_transfer;
        abort_unless($path && Storage::disk(KonfirmasiPembayaranService::DISK)->exists($path), 404);

        return Storage::disk(KonfirmasiPembayaranService::DISK)->response($path, null, [
            'Cache-Control' => 'private, max-age=0, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
