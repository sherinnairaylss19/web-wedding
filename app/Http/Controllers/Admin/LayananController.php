<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Layanan;
use App\Models\LayananFoto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;


/** UC-07: tambah, ubah, hapus layanan (termasuk benefit layanan dan fleksibilitas harga). */
class LayananController extends Controller
{
    private function rules(): array
    {
        return [
            'nama' => 'required|string|max:150',
            'kategori' => ['required', Rule::in(['Wedding', 'Catering'])],
            'deskripsi' => 'required|string|max:1000',
            'harga' => 'required|integer|min:1',
            'harga_normal' => 'nullable|integer|gt:harga',
            'satuan' => 'nullable|string|max:30',
            'tipe_harga' => ['nullable', Rule::in(array_keys(Layanan::TIPE_HARGA))],
            'catatan_harga' => 'nullable|string|max:255',
            'benefit' => 'nullable|array|max:' . Layanan::MAKS_BENEFIT,
            'benefit.*' => 'nullable|string|max:' . Layanan::MAKS_PANJANG_BENEFIT,
            'label' => 'nullable|string|max:40',
            'unggulan' => 'nullable|boolean',
            'urutan' => 'nullable|integer|min:0|max:65535',
            'foto' => 'nullable|image|max:2048',
            'galeri' => 'nullable|array|max:' . Layanan::MAKS_FOTO,
            'galeri.*' => 'image|max:2048',
        ];
    }

    private function pesan(): array
    {
        return ['harga_normal.gt' => 'Harga normal (coret) harus lebih besar dari harga jual.'];
    }

    /** Checkbox yang tidak dicentang tidak terkirim sama sekali, jadi nilainya dibaca dari boolean(); urutan kosong = 0. */
    private function normalisasi(Request $request, array $d): array
    {
        unset($d['galeri']);

        $d['satuan'] = $d['satuan'] ?? '';
        // Harga normal (coret) kosong = tanpa diskon.
        $d['harga_normal'] = $d['harga_normal'] ?? null;
        // Jenis harga kosong = harga tetap (perilaku semua layanan lama); catatan kosong disimpan sebagai null.
        $d['tipe_harga'] = $d['tipe_harga'] ?? Layanan::HARGA_TETAP;
        $d['catatan_harga'] = isset($d['catatan_harga']) && trim($d['catatan_harga']) !== '' ? trim($d['catatan_harga']) : null;
        // Baris benefit kosong dan duplikat dibuang; tidak ada benefit sama sekali = null.
        $d['benefit'] = Layanan::bersihkanBenefit($d['benefit'] ?? null);
        $d['unggulan'] = $request->boolean('unggulan');
        $d['urutan'] = (int) ($d['urutan'] ?? 0);
        return $d;
    }

    public function index()
    {
        return view('admin.layanan.index', ['daftar' => Layanan::with('fotos')->orderBy('kategori', 'desc')->orderBy('nama')->get()]);
    }

    public function store(Request $request)
    {
        $d = $this->normalisasi($request, $request->validate($this->rules(), $this->pesan()));
        if ($request->hasFile('foto')) $d['foto'] = $request->file('foto')->store('layanan', 'public');
        $layanan = Layanan::create($d);
        $this->simpanGaleri($request, $layanan);
        return back()->with('ok', 'Layanan ditambahkan.');
    }

    public function update(Request $request, Layanan $layanan)
    {
        $d = $this->normalisasi($request, $request->validate($this->rules(), $this->pesan()));
        if ($request->hasFile('foto')) {
            if ($layanan->foto && !str_starts_with($layanan->foto, 'photo-') && !str_starts_with($layanan->foto, 'http')) Storage::disk('public')->delete($layanan->foto);
            $d['foto'] = $request->file('foto')->store('layanan', 'public');
        } else {
            unset($d['foto']);
        }
        $layanan->update($d);
        $this->simpanGaleri($request, $layanan);

        return back()->with('ok', 'Layanan diperbarui.');
    }

    /** Tampilkan / sembunyikan layanan di katalog publik tanpa menghapus riwayat pesanan. */
    public function aktif(Layanan $layanan)
    {
        $layanan->update(['aktif' => ! $layanan->aktif]);
        return back()->with('ok', $layanan->aktif
            ? "Layanan \"{$layanan->nama}\" diaktifkan dan tampil di katalog."
            : "Layanan \"{$layanan->nama}\" dinonaktifkan dan disembunyikan dari katalog.");
    }

    public function destroy(Layanan $layanan)
    {
        if (\App\Models\DetailPemesanan::where('layanan_id', $layanan->id)->exists()) {
            return back()->withErrors(['hapus' => 'Layanan sudah dipakai pada pemesanan sehingga tidak dapat dihapus. Gunakan tombol Nonaktifkan agar tidak tampil di katalog.']);
        }
        foreach ($layanan->fotos as $f) $this->hapusBerkas($f->path);
        $layanan->delete();
        return back()->with('ok', 'Layanan dihapus.');
    }

    private function simpanGaleri(Request $request, Layanan $layanan): void
    {
        if (!$request->hasFile('galeri')) return;
        $sisa = max(0, Layanan::MAKS_FOTO - $layanan->fotos()->count());
        $urutan = (int) $layanan->fotos()->max('urutan');
        foreach (array_slice($request->file('galeri'), 0, $sisa) as $berkas) {
            $layanan->fotos()->create(['path' => $berkas->store('layanan/galeri', 'public'), 'urutan' => ++$urutan]);
            }
    }

    private function hapusBerkas(string $path): void
    {
        if (!str_starts_with($path, 'photo-') && !str_starts_with($path, 'http')) Storage::disk('public')->delete($path);
    }

    public function hapusFoto(LayananFoto $foto)
    {
        $this->hapusBerkas($foto->path);
        $foto->delete();
        return back()->with('ok', 'Foto dihapus.');
    }
}
