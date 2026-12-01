<?php

namespace App\Http\Requests;

use App\Models\Pemesanan;
use App\Services\DiskusiPesananService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi balasan / catatan baru dari ADMIN di kotak diskusi sebuah pesanan.
 *
 * Rute ada di balik middleware 'auth' (guard admin), jadi tamu dan akun pelanggan sudah dialihkan ke login admin sebelum
 * sampai di sini; authorize() memastikannya sekali lagi. Pesanan berasal dari route model binding ({pemesanan}), bukan dari body.
 */
class StoreDiskusiPesananAdminRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->route('pemesanan') instanceof Pemesanan;
    }

    /** Spasi di tepi dibuang sebelum validasi, jadi balasan yang hanya berisi spasi ditolak sebagai kosong. */
    protected function prepareForValidation(): void
    {
        if (is_string($v = $this->input('isi_diskusi'))) {
            $this->merge(['isi_diskusi' => trim($v)]);
        }
    }

    public function rules(): array
    {
        return [
            'isi_diskusi' => ['required', 'string', 'min:' . DiskusiPesananService::ISI_MIN, 'max:' . DiskusiPesananService::ISI_MAKS],
        ];
    }

    public function messages(): array
    {
        return [
            'isi_diskusi.required' => 'Isi balasan wajib diisi.',
            'isi_diskusi.string' => 'Isi balasan harus berupa teks.',
            'isi_diskusi.min' => 'Isi balasan minimal ' . DiskusiPesananService::ISI_MIN . ' karakter.',
            'isi_diskusi.max' => 'Isi balasan maksimal ' . DiskusiPesananService::ISI_MAKS . ' karakter.',
        ];
    }

    /** Galat validasi kembali ke kotak diskusi pada halaman detail pesanan. */
    protected function getRedirectUrl(): string
    {
        return route('admin.pemesanan.show', $this->route('pemesanan')) . '#diskusi-pesanan';
    }
}
