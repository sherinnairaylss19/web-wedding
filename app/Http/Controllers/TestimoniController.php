<?php

namespace App\Http\Controllers;

use App\Models\Testimoni;
use App\Services\KelayakanTestimoniService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class TestimoniController extends Controller
{
    /**
     * UC-04: hanya testimoni berstatus Tampil.
     * Untuk pelanggan yang login, form kirim testimoni memakai pilihan pesanan layak (KelayakanTestimoniService::pesananLayak).
     * Pilihan awal datang dari old('kode') (setelah validasi gagal) atau ?kode= (tautan "Beri Testimoni"), dan HANYA dipakai
     * bila kode itu memang ada di daftar layak; kode lain diabaikan. Penentu akhir tetap store().
     */
    public function index(Request $request, KelayakanTestimoniService $kelayakan)
    {
        $tampil = Testimoni::tampil()->with('pemesanan.klien')->latest()->get();

        $pelanggan = $request->user('pelanggan');
        $pesananLayak = $pelanggan ? $kelayakan->pesananLayak($pelanggan) : collect();

        // Nilai dari URL / old input bisa berupa array (?kode[]=x), jadi hanya string yang diterima.
        $kodeQuery = $request->query('kode');
        $kodeAwal = $request->old('kode', $kodeQuery);
        $kodeAwal = is_string($kodeAwal) ? strtoupper(trim($kodeAwal)) : '';
        $kodeDipilih = $kodeAwal !== '' ? $pesananLayak->firstWhere('kode', $kodeAwal)?->kode : null;

        // Testimoni yang sudah dikirim akun ini (status Menunggu / Tampil / Disembunyikan); hanya milik akun yang login.
        $testimoniSaya = $pelanggan
            ? $pelanggan->testimoni()->with('pemesanan')->latest()->latest('id')->get()
            : collect();

        return view('client.testimoni', [
            'tampil' => $tampil,
            'rata' => round($tampil->avg('rating') ?? 0, 1),
            'sebaran' => collect([5, 4, 3, 2, 1])->mapWithKeys(fn($r) => [$r => $tampil->where('rating', $r)->count()]),
            'pesananLayak' => $pesananLayak,
            'testimoniSaya' => $testimoniSaya,
            'kodeDipilih' => $kodeDipilih,
            // Tautan membawa ?kode= tetapi pesanannya tidak layak: form tetap terbuka dengan catatan, tanpa membocorkan alasannya.
            'kodeTidakLayak' => $pelanggan !== null && is_string($kodeQuery) && trim($kodeQuery) !== ''
                && ! $request->session()->hasOldInput('kode') && $kodeDipilih === null,
        ]);
    }

    /**
     * UC-05: kirim testimoni memakai kode pemesanan; tampil setelah disetujui admin.
     * Kelayakan (pesanan milik akun yang login, berstatus Selesai, belum punya testimoni) diputuskan oleh
     * KelayakanTestimoniService, bukan oleh controller ini.
     */
    public function store(Request $request, KelayakanTestimoniService $kelayakan)
    {
        $d = $request->validate([
            // Keberadaan kode sengaja TIDAK divalidasi dengan exists: agar kode milik orang lain / pesanan lama tidak bisa ditebak.
            'kode' => 'required|string|max:30',
            'rating' => 'required|integer|between:1,5',
            'isi' => 'required|string|min:10|max:1000',
            'foto' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ], ['kode.required' => 'Pilih pesanan yang ingin diberi testimoni.', 'isi.min' => 'Testimoni minimal 10 karakter.', 'foto.image' => 'File harus berupa gambar.', 'foto.mimes' => 'Format foto harus JPG, PNG, atau WEBP.', 'foto.max' => 'Ukuran foto maksimal 2 MB.', 'foto.uploaded' => 'Foto gagal diunggah. Pastikan ukurannya maksimal 2 MB.']);

        $pelangganId = auth('pelanggan')->id();
        $p = $kelayakan->cariPesananMilik($pelangganId, $d['kode']);
        if ($pesan = $kelayakan->kendala($p, $pelangganId)) {
            return back()->withInput()->withErrors(['kode' => $pesan]);
        }

        $foto = $request->hasFile('foto') ? $request->file('foto')->store('testimoni', 'public') : null;
        try {
            $p->testimoni()->create(['pelanggan_id' => $pelangganId, 'rating' => $d['rating'], 'isi' => $d['isi'], 'foto' => $foto, 'status_tampil' => Testimoni::STATUS_MENUNGGU]);
        } catch (UniqueConstraintViolationException) {
            // Dua kiriman bersamaan untuk pesanan yang sama: unique(pemesanan_id) menolak yang kedua.
            if ($foto) {
                Storage::disk('public')->delete($foto);
            }
            return back()->withInput()->withErrors(['kode' => KelayakanTestimoniService::PESAN_SUDAH_ADA]);
        }

        return redirect()->route('testimoni')->with('ok', 'Terima kasih! Testimoni Anda akan ditampilkan setelah ditinjau admin.');
    }
}
