<?php

namespace App\Http\Requests;

use App\Models\Pemesanan;
use App\Services\PembatalanMandiriService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi bentuk isian pembatalan mandiri oleh pelanggan.
 *
 * authorize() berjalan SEBELUM validasi: pesanan akun lain, pesanan lama tanpa akun, dan kode yang tidak ada semuanya
 * mendapat 403 yang sama, jadi kode milik orang lain tidak bisa ditebak lewat perbedaan respons. Kode diambil mentah dari
 * URL (bukan route model binding) agar middleware login selalu berjalan lebih dulu.
 *
 * Nama field berawalan "batal" (alasan_batal, paham_batal) agar tidak bentrok dengan field 'alasan' milik form reschedule
 * pada halaman yang sama. Aturan yang bergantung pada data (kelayakan pesanan) ada di PembatalanMandiriService.
 */
class StorePembatalanPemesananRequest extends FormRequest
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

    public function rules(): array
    {
        return [
            'alasan_batal' => ['required', 'string', 'min:' . PembatalanMandiriService::ALASAN_MIN, 'max:' . PembatalanMandiriService::ALASAN_MAKS],
            'paham_batal' => ['accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'alasan_batal.required' => 'Alasan pembatalan wajib diisi.',
            'alasan_batal.string' => 'Alasan pembatalan harus berupa teks.',
            'alasan_batal.min' => 'Alasan pembatalan minimal ' . PembatalanMandiriService::ALASAN_MIN . ' karakter agar tim kami memahami keadaan Anda.',
            'alasan_batal.max' => 'Alasan pembatalan maksimal ' . PembatalanMandiriService::ALASAN_MAKS . ' karakter.',
            'paham_batal.accepted' => 'Centang pernyataan persetujuan terlebih dahulu sebelum membatalkan pesanan.',
        ];
    }
}
