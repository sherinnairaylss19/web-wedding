<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ItemTambahan;
use App\Models\Layanan;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Master item tambahan (add-on) berharga. Menjawab JSON untuk permintaan JSON, selain itu kembali ke halaman asal. */
class ItemTambahanController extends Controller
{
    public function index(Request $request)
    {
        $daftar = ItemTambahan::urut()->get();

        return $request->expectsJson()
            ? response()->json(['data' => $daftar])
            : view('admin.item-tambahan.index', ['daftar' => $daftar]);
    }

    public function store(Request $request)
    {
        $item = ItemTambahan::create($this->data($request));

        return $this->jawab($request, 'Item tambahan ditambahkan.', $item, 201);
    }

    public function update(Request $request, ItemTambahan $itemTambahan)
    {
        $itemTambahan->update($this->data($request, $itemTambahan));

        return $this->jawab($request, 'Item tambahan diperbarui.', $itemTambahan);
    }

    /** Tampilkan / sembunyikan dari pilihan add-on tanpa menghapus. */
    public function aktif(Request $request, ItemTambahan $itemTambahan)
    {
        $itemTambahan->update(['aktif' => ! $itemTambahan->aktif]);

        return $this->jawab($request, $itemTambahan->aktif ? 'Item tambahan diaktifkan.' : 'Item tambahan dinonaktifkan.', $itemTambahan);
    }

    /** Aman dihapus: pesanan yang sudah ada menyimpan potret nama dan harganya sendiri. */
    public function destroy(Request $request, ItemTambahan $itemTambahan)
    {
        $itemTambahan->delete();

        return $this->jawab($request, 'Item tambahan dihapus.');
    }

    private function data(Request $request, ?ItemTambahan $item = null): array
    {
        if (is_string($request->input('nama'))) {
            $request->merge(['nama' => Layanan::bersihkanBenefit([$request->input('nama')])[0] ?? '']);
        }
        // Nama adalah pengenal item pada pesanan, jadi harus unik tanpa membedakan huruf besar/kecil.
        $unik = function (string $attribute, mixed $value, \Closure $fail) use ($item) {
            $kembar = ItemTambahan::pluck('nama', 'id')->except($item?->id ?? 0)
                ->contains(fn ($n) => mb_strtolower($n) === mb_strtolower((string) $value));
            if ($kembar) $fail('Item tambahan dengan nama ini sudah ada.');
        };

        $d = $request->validate([
            'nama' => ['required', 'string', 'max:' . Layanan::MAKS_PANJANG_BENEFIT, $unik],
            'harga' => 'required|integer|min:1|max:100000000000',
            'satuan' => ['required', Rule::in(array_keys(ItemTambahan::SATUAN))],
            // Harga per porsi hanya masuk akal untuk Catering (paket Wedding selalu berjumlah 1).
            'kategori' => ['nullable', Rule::in(['Wedding', 'Catering']), 'required_if:satuan,' . ItemTambahan::SATUAN_PER_PORSI,
                Rule::when($request->input('satuan') === ItemTambahan::SATUAN_PER_PORSI, [Rule::in(['Catering'])])],
            'aktif' => 'nullable|boolean',
            'urutan' => 'nullable|integer|min:0|max:65535',
        ], [
            'nama.required' => 'Nama item wajib diisi.',
            'nama.max' => 'Nama item maksimal :max karakter.',
            'harga.required' => 'Harga wajib diisi.',
            'harga.integer' => 'Harga harus berupa angka bulat (rupiah).',
            'harga.min' => 'Harga minimal Rp 1.',
            'harga.max' => 'Harga terlalu besar.',
            'satuan.required' => 'Tipe satuan wajib dipilih.',
            'satuan.in' => 'Tipe satuan tidak dikenal.',
            'urutan.integer' => 'Urutan harus berupa angka bulat.',
            'urutan.max' => 'Urutan maksimal :max.',
            'kategori.required_if' => 'Item per porsi harus berkategori Catering.',
            'kategori.in' => 'Item per porsi harus berkategori Catering.',
        ]);

        $d['kategori'] = $d['kategori'] ?? null;
        $d['aktif'] = $request->has('aktif') ? $request->boolean('aktif') : ($item?->aktif ?? true);
        $d['urutan'] = (int) ($d['urutan'] ?? $item?->urutan ?? 0);

        return $d;
    }

    private function jawab(Request $request, string $pesan, ?ItemTambahan $item = null, int $status = 200)
    {
        return $request->expectsJson()
            ? response()->json(['pesan' => $pesan, 'data' => $item], $status)
            : back()->with('ok', $pesan);
    }
}
