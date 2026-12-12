<?php

namespace App\Http\Requests;

use App\Models\{KonfirmasiPembayaran, Pembayaran, Pemesanan};
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi pengiriman konfirmasi pembayaran oleh pelanggan.
 *
 * authorize() berjalan SEBELUM validasi: pesanan akun lain, pesanan lama tanpa akun, dan kode yang tidak ada semuanya
 * mendapat 403 yang sama, jadi kode milik orang lain tidak bisa ditebak lewat perbedaan respons. Kode pesanan diambil
 * mentah dari URL (bukan route model binding) agar middleware login selalu berjalan lebih dulu.
 *
 * Aturan yang bergantung pada data (sisa tagihan, DP vs pelunasan, konfirmasi ganda) ada di KonfirmasiPembayaranService
 * dan dicek ulang di dalam transaksi dengan kunci baris.
 */
class StoreKonfirmasiPembayaranRequest extends FormRequest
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
        $kanal = $this->input('kanal');
        $hariIni = now('Asia/Jakarta')->toDateString();
        $sejak = $this->pemesanan()?->created_at?->copy()->timezone('Asia/Jakarta')->toDateString() ?? $hariIni;

        return [
            'jenis_pembayaran' => ['required', Rule::in(KonfirmasiPembayaran::JENIS)],
            'kanal' => ['required', Rule::in(Pembayaran::KANAL)],
            'nominal' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'tanggal_bayar' => ['required', 'date_format:Y-m-d', "before_or_equal:{$hariIni}", "after_or_equal:{$sejak}"],
            // Transfer manual & QRIS: bukti wajib. Virtual Account: cukup nomor referensi, atau bukti bila referensi kosong.
            'bukti_transfer' => [
                in_array($kanal, [Pembayaran::KANAL_MANUAL, Pembayaran::KANAL_QRIS], true) ? 'required' : 'nullable',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:4096',
            ],
            'referensi' => [$kanal === Pembayaran::KANAL_VA ? 'required_without:bukti_transfer' : 'nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9 .\/_-]+$/'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'jenis_pembayaran.required' => 'Pilih jenis pembayaran (DP atau Pelunasan).',
            'jenis_pembayaran.in' => 'Jenis pembayaran tidak dikenal.',
            'kanal.required' => 'Pilih kanal pembayaran (Virtual Account atau Transfer Manual).',
            'kanal.in' => 'Kanal pembayaran tidak dikenal.',
            'nominal.required' => 'Nominal pembayaran wajib diisi.',
            'nominal.integer' => 'Nominal harus berupa angka bulat tanpa titik atau koma.',
            'nominal.min' => 'Nominal minimal Rp 1.',
            'nominal.max' => 'Nominal terlalu besar.',
            'tanggal_bayar.required' => 'Tanggal pembayaran wajib diisi.',
            'tanggal_bayar.date_format' => 'Format tanggal pembayaran tidak valid.',
            'tanggal_bayar.before_or_equal' => 'Tanggal pembayaran tidak boleh di masa depan.',
            'tanggal_bayar.after_or_equal' => 'Tanggal pembayaran tidak boleh sebelum pesanan dibuat.',
            'kanal.required' => 'Pilih kanal pembayaran (Virtual Account, Transfer Manual, atau QRIS).',
            'bukti_transfer.required' => 'Bukti pembayaran wajib diunggah untuk Transfer Manual dan QRIS.',
            'bukti_transfer.image' => 'Bukti transfer harus berupa gambar.',
            'bukti_transfer.mimes' => 'Format bukti harus JPG, PNG, atau WEBP.',
            'bukti_transfer.max' => 'Ukuran bukti maksimal 4 MB.',
            'bukti_transfer.uploaded' => 'Bukti gagal diunggah. Pastikan ukurannya maksimal 4 MB.',
            'referensi.required_without' => 'Isi nomor referensi / nomor Virtual Account, atau unggah bukti pembayaran.',
            'referensi.max' => 'Nomor referensi maksimal 60 karakter.',
            'referensi.regex' => 'Nomor referensi hanya boleh berisi huruf, angka, spasi, dan tanda . / _ -',
            'catatan.max' => 'Catatan maksimal 255 karakter.',
        ];
    }
}
