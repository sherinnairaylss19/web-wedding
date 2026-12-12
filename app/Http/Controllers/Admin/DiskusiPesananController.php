<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDiskusiPesananAdminRequest;
use App\Models\Pemesanan;
use App\Services\{DiskusiPesananService, NotifikasiService};

/**
 * Admin membalas / menambah catatan di kotak diskusi sebuah pesanan. Rute ada di balik middleware 'auth' (guard admin):
 * tamu dan akun pelanggan diarahkan ke login admin. Pesan tampil juga bagi pelanggan pemilik pesanan.
 */
class DiskusiPesananController extends Controller
{
    public function store(StoreDiskusiPesananAdminRequest $request, Pemesanan $pemesanan, DiskusiPesananService $layanan, NotifikasiService $notifikasi)
    {
        $pesan = $layanan->kirimDariAdmin($pemesanan, $request->user(), $request->validated('isi_diskusi'));

        // Notifikasi in-app untuk pelanggan pemilik pesanan (5E); kegagalan hanya dilaporkan, tidak menggagalkan balasan.
        $notifikasi->diskusiDariAdmin($pemesanan, $pesan);

        return redirect()->to(route('admin.pemesanan.show', $pemesanan) . '#diskusi-pesanan')
            ->with('ok', 'Balasan terkirim dan dapat dilihat pelanggan di halaman status pesanannya.');
    }
}
