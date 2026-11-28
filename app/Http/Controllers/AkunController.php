<?php

namespace App\Http\Controllers;

use App\Models\Pemesanan;
use Illuminate\Http\Request;

/** Halaman "Akun Saya": profil, pemesanan aktif, dan riwayat pesanan milik pelanggan yang sedang login. */
class AkunController extends Controller
{
    public function index(Request $request)
    {
        $pelanggan = $request->user('pelanggan');

        // Hanya pesanan yang tertaut ke akun ini (pelanggan_id). Pesanan lama tanpa akun tidak tampil di sini maupun di Cek Pesanan.
        $pesanan = $pelanggan->pemesanan()->with('klien', 'detail.layanan', 'testimoni')->orderByDesc('id')->get();

        [$aktif, $riwayat] = $pesanan->partition(fn (Pemesanan $p) => in_array($p->status_pemesanan, Pemesanan::STATUS_AKTIF, true));

        return view('pelanggan.akun', [
            'pelanggan' => $pelanggan,
            'aktif' => $aktif->values(),
            'riwayat' => $riwayat->values(),
            // Satu akun = satu pemesanan aktif: selama masih ada yang aktif, pemesanan baru belum bisa dibuat.
            'bisaPesan' => $aktif->isEmpty() || ! config('ikes.pemesanan.satu_pemesanan_aktif'),
        ]);
    }
}
