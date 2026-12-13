<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ItemTambahan;
use App\Models\Layanan;
use App\Models\LayananFoto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;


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
            // Sejajar dengan benefit[] (indeks sama). Tidak dikirim = harga lama dipertahankan menurut nama poin.
            'benefit_harga' => 'nullable|array|max:' . Layanan::MAKS_BENEFIT,
            'benefit_harga.*' => 'nullable|integer|min:0|max:100000000000',
            'benefit_satuan' => 'nullable|array|max:' . Layanan::MAKS_BENEFIT,
            'benefit_satuan.*' => ['nullable', Rule::in(array_keys(ItemTambahan::SATUAN))],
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
        return [
            'harga_normal.gt' => 'Harga normal (coret) harus lebih besar dari harga jual.',
            'benefit_harga.*.integer' => 'Harga poin benefit harus berupa angka bulat (rupiah).',
            'benefit_harga.*.min' => 'Harga poin benefit tidak boleh negatif.',
            'benefit_harga.*.max' => 'Harga poin benefit terlalu besar.',
        ];
    }

    /** Checkbox yang tidak dicentang tidak terkirim sama sekali, jadi nilainya dibaca dari boolean(); urutan kosong = 0. */
    private function normalisasi(Request $request, array $d, ?Layanan $lama = null): array
    {
        unset($d['galeri'], $d['benefit_harga'], $d['benefit_satuan']);

        $d['satuan'] = $d['satuan'] ?? '';
        // Harga normal (coret) kosong = tanpa diskon.
        $d['harga_normal'] = $d['harga_normal'] ?? null;
        // Jenis harga kosong = harga tetap (perilaku semua layanan lama); catatan kosong disimpan sebagai null.
        $d['tipe_harga'] = $d['tipe_harga'] ?? Layanan::HARGA_TETAP;
        $d['catatan_harga'] = isset($d['catatan_harga']) && trim($d['catatan_harga']) !== '' ? trim($d['catatan_harga']) : null;
        // Baris benefit kosong dan duplikat dibuang; tidak ada benefit sama sekali = null.
        $d['benefit'] = $this->benefitBerharga($request, $d, $lama);
        $d['unggulan'] = $request->boolean('unggulan');
        $d['urutan'] = (int) ($d['urutan'] ?? 0);
        return $d;
    }

    /** Gabungkan nama poin dengan harganya. Total harga poin harus di bawah harga layanan agar subtotal selalu positif. */
    private function benefitBerharga(Request $request, array $d, ?Layanan $lama): ?array
    {
        $harga = $request->input('benefit_harga');
        $satuan = $request->input('benefit_satuan');
        $sebelum = collect($lama?->item_benefit)->keyBy(fn ($i) => mb_strtolower($i['nama']));

        $items = [];
        foreach ($d['benefit'] ?? [] as $i => $nama) {
            $nama = Layanan::bersihkanBenefit([$nama])[0] ?? null;
            if ($nama === null) continue;
            $ada = $sebelum->get(mb_strtolower($nama));
            $items[] = [
                'nama' => $nama,
                'harga' => is_array($harga) ? ($harga[$i] ?? null) : ($ada['harga'] ?? null),
                // Paket Wedding selalu nominal tetap; Catering mengikuti kiriman form, data lama, lalu bawaan (per porsi).
                'satuan' => $d['kategori'] === 'Wedding' ? ItemTambahan::SATUAN_TETAP
                    : ((is_array($satuan) ? ($satuan[$i] ?? null) : null)
                        ?? (($ada['harga'] ?? null) ? $ada['satuan'] : Layanan::satuanBenefitBawaan($d['kategori']))),
            ];
        }
        $benefit = Layanan::susunBenefit($items, $d['kategori']);

        if (collect($benefit)->sum(fn ($i) => is_array($i) ? $i['harga'] : 0) >= (int) $d['harga']) {
            throw ValidationException::withMessages(['benefit_harga' => 'Total harga poin benefit harus lebih kecil dari harga layanan.']);
        }

        return $benefit;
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
        $d = $this->normalisasi($request, $request->validate($this->rules(), $this->pesan()), $layanan);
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
