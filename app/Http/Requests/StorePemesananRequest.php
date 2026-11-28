<?php

namespace App\Http\Requests;

use App\Models\Pembayaran;
use App\Rules\NomorWhatsApp;
use App\Services\AturanPemesananService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi form pemesanan publik. Aturan yang hanya bergantung pada input (format, jendela tanggal H-30..H-90,
 * maksimal 2 layanan berbeda) ada di sini. Aturan yang bergantung pada data (kuota per tanggal, 1 user = 1 pemesanan
 * aktif) dicek di dalam transaksi penyimpanan, lihat AturanPemesananService.
 *
 * Catatan umum pemesanan (field "catatan") tidak lagi diterima: permintaan khusus ditulis per layanan lewat
 * items.*.custom_request.
 */
class StorePemesananRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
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
            'items' => 'required|array|min:1|max:10',
            'items.*.layanan_id' => ['required', Rule::exists('layanan', 'id')->where('aktif', true)],
            'items.*.jumlah' => 'required|integer|min:1|max:100000',
            'items.*.custom_request' => 'nullable|string|max:1000',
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

        return [
            'items.required' => 'Pilih minimal satu layanan.',
            'items.max' => 'Terlalu banyak baris layanan. Gabungkan baris yang sama.',
            'items.*.layanan_id.required' => 'Silakan pilih layanan pada setiap baris, atau hapus baris yang kosong.',
            'items.*.layanan_id.exists' => 'Layanan yang dipilih sudah tidak tersedia.',
            'items.*.jumlah.required' => 'Jumlah wajib diisi pada setiap layanan.',
            'items.*.jumlah.min' => 'Jumlah minimal 1.',
            'items.*.custom_request.max' => 'Custom request maksimal 1000 karakter per layanan.',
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
                $ids = collect($items)->pluck('layanan_id')->filter()->unique();
                if ($ids->count() > $aturan->maksLayanan()) {
                    $v->errors()->add('items', 'Maksimal ' . $aturan->maksLayanan() . ' layanan berbeda dalam satu pemesanan.');
                }
            }
        }];
    }
}
