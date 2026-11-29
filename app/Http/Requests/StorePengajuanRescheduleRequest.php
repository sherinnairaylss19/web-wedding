<?php

namespace App\Http\Requests;

use App\Models\Pemesanan;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi bentuk isian pengajuan reschedule oleh pelanggan.
 *
 * authorize() berjalan SEBELUM validasi: pesanan akun lain, pesanan lama tanpa akun, dan kode yang tidak ada semuanya
 * mendapat 403 yang sama, jadi kode milik orang lain tidak bisa ditebak lewat perbedaan respons. Kode diambil mentah dari
 * URL (bukan route model binding) agar middleware login selalu berjalan lebih dulu.
 *
 * Aturan yang bergantung pada data (kelayakan pesanan, jendela tanggal, kuota) ada di PengajuanRescheduleService.
 */
class StorePengajuanRescheduleRequest extends FormRequest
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
            'tanggal_baru' => ['required', 'date_format:Y-m-d'],
            'alasan' => ['required', 'string', 'min:10', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'tanggal_baru.required' => 'Tanggal baru wajib diisi.',
            'tanggal_baru.date_format' => 'Format tanggal baru tidak valid.',
            'alasan.required' => 'Alasan reschedule wajib diisi.',
            'alasan.string' => 'Alasan reschedule harus berupa teks.',
            'alasan.min' => 'Alasan reschedule minimal 10 karakter agar tim kami memahami kebutuhan Anda.',
            'alasan.max' => 'Alasan reschedule maksimal 500 karakter.',
        ];
    }
}
