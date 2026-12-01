<?php

namespace App\Http\Requests;

use App\Models\Pemesanan;
use App\Services\DiskusiPesananService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi pesan baru dari PELANGGAN di kotak diskusi pesanannya.
 *
 * authorize() berjalan SEBELUM validasi: pesanan akun lain, pesanan lama tanpa akun, pesanan yang sudah dihapus, dan kode
 * yang tidak ada semuanya mendapat 403 yang sama, jadi kode milik orang lain tidak bisa ditebak lewat perbedaan respons.
 * Kode diambil mentah dari URL (bukan route model binding) agar middleware login selalu berjalan lebih dulu; pemesanan_id
 * tidak pernah dibaca dari request body.
 */
class StoreDiskusiPesananRequest extends FormRequest
{
    private ?Pemesanan $pemesanan = null;
    private bool $dimuat = false;

    /** Pesanan dari kode di URL (null bila tidak ada). Hanya dibaca sekali per permintaan. */
    public function pemesanan(): ?Pemesanan
    {
        if (! $this->dimuat) {
            $this->dimuat = true;
            $this->pemesanan = Pemesanan::where('kode', strtoupper(trim((string) $this->route('pemesanan'))))->first();
        }

        return $this->pemesanan;
    }

    public function authorize(): bool
    {
        $pelanggan = $this->user('pelanggan');
        $p = $this->pemesanan();

        return $pelanggan !== null && $p !== null && $p->milikPelanggan($pelanggan->id);
    }

    /** Spasi di tepi dibuang sebelum validasi, jadi pesan yang hanya berisi spasi ditolak sebagai kosong. */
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
            'isi_diskusi.required' => 'Isi pesan wajib diisi.',
            'isi_diskusi.string' => 'Isi pesan harus berupa teks.',
            'isi_diskusi.min' => 'Isi pesan minimal ' . DiskusiPesananService::ISI_MIN . ' karakter.',
            'isi_diskusi.max' => 'Isi pesan maksimal ' . DiskusiPesananService::ISI_MAKS . ' karakter.',
        ];
    }

    /** Galat validasi selalu kembali ke kotak diskusi pada halaman status pesanan ini. */
    protected function getRedirectUrl(): string
    {
        return route('pemesanan.status', ['pemesanan' => (string) $this->route('pemesanan')]) . '#diskusi-pesanan';
    }
}
