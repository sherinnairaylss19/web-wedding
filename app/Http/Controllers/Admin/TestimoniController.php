<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Testimoni;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** UC-13: setujui / sembunyikan testimoni. */
class TestimoniController extends Controller
{
    public function index(Request $request)
    {
        // Nilai ?status= yang bukan string (mis. ?status[]=x) atau bukan status sah dianggap "Semua".
        $s = $request->query('status');
        $s = is_string($s) && in_array($s, Testimoni::STATUS_SEMUA, true) ? $s : null;

        // id sebagai pemisah urutan: dua testimoni dengan waktu sama tetap berurutan pasti (terbaru di atas).
        $q = Testimoni::with('pemesanan.klien', 'pelanggan')->latest()->latest('id');
        if ($s !== null) {
            $q->where('status_tampil', $s);
        }

        return view('admin.testimoni.index', [
            'daftar' => $q->get(), 'aktif' => $s ?: 'Semua',
            'hitung' => Testimoni::selectRaw('status_tampil, count(*) n')->groupBy('status_tampil')->pluck('n', 'status_tampil'),
        ]);
    }

    public function update(Request $request, Testimoni $testimoni)
    {
        $d = $request->validate(['status_tampil' => ['required', Rule::in(Testimoni::STATUS_SEMUA)]]);
        $testimoni->update($d);

        $akibat = match ($d['status_tampil']) {
            Testimoni::STATUS_TAMPIL => 'Testimoni kini tampil di beranda dan halaman Testimoni.',
            Testimoni::STATUS_DISEMBUNYIKAN => 'Testimoni tidak lagi tampil di halaman publik.',
            default => 'Testimoni dikembalikan ke antrean peninjauan.',
        };

        return back()->with('ok', 'Status testimoni diperbarui. ' . $akibat);
    }
}
