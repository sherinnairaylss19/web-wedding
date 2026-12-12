<?php

namespace App\Http\Controllers;

use App\Models\NotifikasiPesanan;
use App\Services\NotifikasiService;
use Illuminate\Http\Request;

/**
 * Pusat notifikasi pelanggan (tahap 5E). Semua rute di balik middleware 'pelanggan' (tamu diarahkan ke /masuk).
 *
 * Pelanggan hanya dapat melihat dan menandai notifikasi MILIKNYA. Notifikasi dicari lewat scope akun yang login, dengan id mentah dari URL
 * (bukan route model binding, yang berjalan sebelum middleware login): id yang tidak ada, milik pelanggan lain, atau milik admin semuanya
 * mendapat 403 yang sama, jadi id orang lain tidak bisa ditebak lewat perbedaan respons.
 */
class NotifikasiController extends Controller
{
    public function index(Request $request, NotifikasiService $layanan)
    {
        $pelanggan = $request->user('pelanggan');
        $belumSaja = $request->query('status') === 'belum';

        $q = NotifikasiPesanan::untukPelanggan($pelanggan->id)->with('pemesanan')->terbaru();
        if ($belumSaja) {
            $q->belumDibaca();
        }

        return view('client.notifikasi', [
            'daftar' => $q->paginate(15)->withQueryString(),
            'belumSaja' => $belumSaja,
            'jumlahBelumDibaca' => $layanan->jumlahBelumDibacaPelanggan($pelanggan->id),
            'jumlahSemua' => NotifikasiPesanan::untukPelanggan($pelanggan->id)->count(),
        ]);
    }

    /** Tandai satu notifikasi dibaca. */
    public function baca(Request $request, string $notifikasi, NotifikasiService $layanan)
    {
        $layanan->tandaiDibaca($this->milik($request, $notifikasi));

        return redirect()->route('notifikasi.index', $request->only('status'))->with('ok', 'Notifikasi ditandai sudah dibaca.');
    }

    /** Tandai semua notifikasi pelanggan dibaca. */
    public function bacaSemua(Request $request, NotifikasiService $layanan)
    {
        $n = $layanan->tandaiSemuaPelangganDibaca($request->user('pelanggan')->id);

        return redirect()->route('notifikasi.index')->with('ok', $n > 0 ? "{$n} notifikasi ditandai sudah dibaca." : 'Semua notifikasi sudah dibaca.');
    }

    /** Buka tujuan notifikasi (detail / status pesanan): tandai dibaca lalu alihkan ke URL internal. */
    public function buka(Request $request, string $notifikasi, NotifikasiService $layanan)
    {
        $n = $this->milik($request, $notifikasi);
        $layanan->tandaiDibaca($n);

        return $n->urlAman() ? redirect()->to($n->urlAman()) : redirect()->route('notifikasi.index');
    }

    /** Notifikasi milik pelanggan yang login, atau 403. */
    private function milik(Request $request, string $id): NotifikasiPesanan
    {
        return NotifikasiPesanan::untukPelanggan($request->user('pelanggan')->id)->whereKey($id)->first() ?? abort(403);
    }
}
