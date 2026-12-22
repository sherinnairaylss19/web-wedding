<?php

namespace App\Http\Requests;

use App\Models\ItemTambahan;
use App\Models\Layanan;
use App\Models\Pembayaran;
use App\Rules\NomorWhatsApp;
use App\Services\AturanPemesananService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi form pemesanan publik. Aturan yang hanya bergantung pada input (format, jendela tanggal H-30..H-90,
 * tidak boleh ada layanan ganda, maksimal 1 paket Wedding) ada di sini. Aturan yang bergantung pada data (kuota per tanggal, 1 user = 1 pemesanan
 * aktif) dicek di dalam transaksi penyimpanan, lihat AturanPemesananService.
 *
 * Catatan umum pemesanan (field "catatan") tidak lagi diterima: permintaan khusus ditulis per layanan lewat
 * items.*.custom_request.
 */
class StorePemesananRequest extends FormRequest
{
    /** Pengaman ukuran kiriman, bukan aturan bisnis: jumlah layanan Catering dalam satu pemesanan tidak dibatasi. */
    public const MAKS_BARIS = 50;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('items')) {
            $this->merge(['items' => self::rapikanItems($this->input('items'))]);
        }
    }

    /**
     * Buang poin benefit kosong dan duplikat sebelum divalidasi, sehingga batas 20 dihitung dari poin yang benar-benar terisi.
     * Nilai yang bukan teks dibiarkan agar ditolak validasi.
     */
    public static function rapikanItems(mixed $items): mixed
    {
        if (! is_array($items)) return $items;

        // Poin boleh berupa teks, {nama}, atau {addon_id}. Hanya nama yang dipakai: harga dan tipe kiriman browser diabaikan.
        // addon_id yang tidak dikenal dibiarkan apa adanya agar ditolak validasi.
        $addon = null;
        $keNama = function (mixed $p) use (&$addon) {
            if (! is_array($p)) return $p;
            if (is_numeric($p['addon_id'] ?? null)) {
                $addon ??= ItemTambahan::aktif()->pluck('nama', 'id');

                return $addon[(int) $p['addon_id']] ?? $p;
            }

            return is_string($p['nama'] ?? null) ? $p['nama'] : $p;
        };

        foreach ($items as &$row) {
            if (! is_array($row) || ! is_array($row['custom_benefits'] ?? null)) continue;
            $poin = array_map($keNama, $row['custom_benefits']);
            $teks = array_filter($poin, 'is_string');
            $lain = array_filter($poin, fn ($p) => $p !== null && ! is_string($p));
            $row['custom_benefits'] = [...(Layanan::bersihkanBenefit($teks) ?? []), ...array_values($lain)];
        }

        return $items;
    }

    /** Aturan items, dipakai bersama oleh penyimpanan dan pratinjau harga. */
    public static function aturanItems(): array
    {
        // Panjang tiap poin dicek di closure (bukan aturan "custom_benefits.*") agar daftar kosong tetap ikut di validated().
        $panjangPoin = function (string $attribute, mixed $value, \Closure $fail) {
            foreach (is_array($value) ? $value : [] as $p) {
                if (! is_string($p) || mb_strlen($p) > Layanan::MAKS_PANJANG_BENEFIT) {
                    $fail('Setiap poin benefit harus berupa teks, maksimal ' . Layanan::MAKS_PANJANG_BENEFIT . ' karakter.');
                    return;
                }
            }
        };

        return [
            'items' => 'required|array|min:1|max:' . self::MAKS_BARIS,
            'items.*.layanan_id' => ['required', 'integer', 'distinct', Rule::exists('layanan', 'id')->where('aktif', true)],
            'items.*.jumlah' => 'required|integer|min:1|max:100000',
            'items.*.custom_request' => 'nullable|string|max:1000',
            'items.*.custom_benefits' => ['nullable', 'array', 'max:' . Layanan::MAKS_BENEFIT, $panjangPoin],
        ];
    }

    public static function pesanItems(): array
    {
        return [
            'items.required' => 'Pilih minimal satu layanan.',
            'items.max' => 'Terlalu banyak baris layanan (maksimal ' . self::MAKS_BARIS . ').',
            'items.*.layanan_id.required' => 'Silakan pilih layanan pada setiap baris, atau hapus baris yang kosong.',
            'items.*.layanan_id.integer' => 'Layanan yang dipilih sudah tidak tersedia.',
            'items.*.layanan_id.exists' => 'Layanan yang dipilih sudah tidak tersedia.',
            'items.*.layanan_id.distinct' => 'Layanan yang sama tidak boleh dipilih lebih dari satu kali.',
            'items.*.jumlah.required' => 'Jumlah wajib diisi pada setiap layanan.',
            'items.*.jumlah.min' => 'Jumlah minimal 1.',
            'items.*.jumlah.max' => 'Jumlah maksimal 100.000.',
            'items.*.jumlah.integer' => 'Jumlah harus berupa angka bulat.',
            'items.*.custom_request.max' => 'Custom request maksimal 1000 karakter per layanan.',
            'items.*.custom_benefits.max' => 'Maksimal ' . Layanan::MAKS_BENEFIT . ' poin benefit per layanan.',
        ];
    }

    public function rules(): array
    {
        // Titik peta bersifat opsional, tetapi lat dan lng harus datang berpasangan dan berada dalam rentang koordinat bumi.
        $lat = fn (string $pasangan) => ['nullable', 'numeric', 'between:-90,90', "required_with:{$pasangan}"];
        $lng = fn (string $pasangan) => ['nullable', 'numeric', 'between:-180,180', "required_with:{$pasangan}"];

        return [
            'nama' => 'required|string|min:3|max:100',
            'no_hp' => ['required', new NomorWhatsApp()],
            'alamat' => 'nullable|string|max:255',
            'alamat_lat' => $lat('alamat_lng'),
            'alamat_lng' => $lng('alamat_lat'),
            ...self::aturanItems(),
            'tanggal_acara' => 'required|date',
            'lokasi_acara' => 'required|string|min:3|max:255',
            'lokasi_lat' => $lat('lokasi_lng'),
            'lokasi_lng' => $lng('lokasi_lat'),
            'lokasi_detail' => 'nullable|string|max:255',
            'metode_bayar_pilihan' => ['nullable', Rule::in(Pembayaran::KANAL)],
        ];
    }

    public function messages(): array
    {
        $pesanTitik = [];
        foreach (['alamat' => 'alamat Anda', 'lokasi' => 'lokasi acara'] as $k => $nama) {
            foreach (['lat', 'lng'] as $sisi) {
                foreach (['numeric', 'between', 'required_with'] as $aturan) {
                    $pesanTitik["{$k}_{$sisi}.{$aturan}"] = "Titik peta {$nama} tidak valid. Pilih ulang titik pada peta atau hapus titiknya.";
                }
            }
        }

        return self::pesanItems() + [
            'metode_bayar_pilihan.in' => 'Metode pembayaran tidak dikenal.',
        ] + $pesanTitik;
    }

    /** Pemeriksaan yang butuh beberapa field sekaligus; berjalan setelah aturan di rules(). */
    public function after(): array
    {
        return [function (Validator $v) {
            $aturan = app(AturanPemesananService::class);

            if (! $v->errors()->has('tanggal_acara') && filled($this->input('tanggal_acara'))) {
                if ($pesan = $aturan->pesanJikaDiLuarJendela((string) $this->input('tanggal_acara'))) {
                    $v->errors()->add('tanggal_acara', $pesan);
                }
            }

            $items = $this->input('items');
            if (! $v->errors()->has('items') && is_array($items)) {
                if ($pesan = $aturan->pesanJikaWeddingGanda(collect($items)->pluck('layanan_id'))) {
                    $v->errors()->add('items', $pesan);
                }
            }
        }];
    }
}
