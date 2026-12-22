<?php

namespace App\Http\Requests;

use App\Models\{Pemesanan, TransaksiPembayaran};
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi tombol "Buat VA otomatis" di halaman status pesanan.
 *
 * Seperti StoreKonfirmasiPembayaranRequest: authorize() berjalan SEBELUM validasi, dan pesanan akun lain, pesanan lama tanpa akun,
 * serta kode yang tidak ada semuanya mendapat 403 yang sama. Kode pesanan diambil mentah dari URL (bukan route model binding)
 * agar middleware login selalu berjalan lebih dulu.
 *
 * Nominal TIDAK diterima dari browser: VirtualAccountDinamisService::buat() menghitungnya dari kondisi pesanan saat dikunci.
 * Nama field memakai akhiran _va agar galatnya tidak bercampur dengan galat form konfirmasi manual di halaman yang sama.
 */
class StoreVirtualAccountRequest extends FormRequest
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
            'jenis_va' => ['required', Rule::in(TransaksiPembayaran::JENIS)],
            'bank_va' => ['required', Rule::in(TransaksiPembayaran::BANK)],
        ];
    }

    public function messages(): array
    {
        return [
            'jenis_va.required' => 'Pilih jenis tagihan (DP atau Pelunasan).',
            'jenis_va.in' => 'Jenis tagihan tidak dikenal.',
            'bank_va.required' => 'Pilih bank untuk Virtual Account.',
            'bank_va.in' => 'Bank yang dipilih tidak tersedia.',
        ];
    }

    /** Validasi gagal kembali ke halaman status (bagian VA), bukan ke halaman sebelumnya yang tidak pasti. */
    protected function getRedirectUrl(): string
    {
        return route('pemesanan.status', ['pemesanan' => strtoupper(trim((string) $this->route('pemesanan')))]) . '#va-dinamis';
    }
}
