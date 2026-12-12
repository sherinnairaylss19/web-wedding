<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NotifikasiPesanan;
use App\Services\NotifikasiService;
use Illuminate\Http\Request;

/**
 * Pusat notifikasi admin (tahap 5E). Semua rute di balik middleware 'auth' (guard admin): tamu dan akun pelanggan dialihkan ke login admin.
 *
 * Admin hanya mengakses notifikasi bertipe admin (kotak masuk bersama atau yang ditujukan ke dirinya); notifikasi pelanggan tidak pernah
 * terjangkau lewat rute ini (404). Kotak masuk bersama: satu admin yang menandai dibaca menandainya untuk semua.
 */
class NotifikasiController extends Controller
{
    public function index(Request $request, NotifikasiService $layanan)
    {
        $adminId = $request->user()->id;
        $belumSaja = $request->query('status') === 'belum';

        $q = NotifikasiPesanan::untukAdmin($adminId)->with('pemesanan')->terbaru();
        if ($belumSaja) {
            $q->belumDibaca();
        }

        return view('admin.notifikasi.index', [
            'daftar' => $q->paginate(20)->withQueryString(),
            'belumSaja' => $belumSaja,
            'jumlahBelumDibaca' => $layanan->jumlahBelumDibacaAdmin($adminId),
            'jumlahSemua' => NotifikasiPesanan::untukAdmin($adminId)->count(),
        ]);
    }

    /** Tandai satu notifikasi dibaca. */
    public function baca(Request $request, string $notifikasi, NotifikasiService $layanan)
    {
        $layanan->tandaiDibaca($this->temukan($request, $notifikasi));

        return redirect()->route('admin.notifikasi.index', $request->only('status'))->with('ok', 'Notifikasi ditandai sudah dibaca.');
    }

    /** Tandai semua notifikasi admin dibaca. */
    public function bacaSemua(Request $request, NotifikasiService $layanan)
    {
        $n = $layanan->tandaiSemuaAdminDibaca($request->user()->id);

        return redirect()->route('admin.notifikasi.index')->with('ok', $n > 0 ? "{$n} notifikasi ditandai sudah dibaca." : 'Semua notifikasi sudah dibaca.');
    }

    /** Buka pesanan terkait: tandai dibaca lalu alihkan ke URL internal. */
    public function buka(Request $request, string $notifikasi, NotifikasiService $layanan)
    {
        $n = $this->temukan($request, $notifikasi);
        $layanan->tandaiDibaca($n);

        return $n->urlAman() ? redirect()->to($n->urlAman()) : redirect()->route('admin.notifikasi.index');
    }

    /** Notifikasi admin yang dapat diakses admin ini, atau 404. */
    private function temukan(Request $request, string $id): NotifikasiPesanan
    {
        return NotifikasiPesanan::untukAdmin($request->user()->id)->whereKey($id)->first() ?? abort(404);
    }
}
