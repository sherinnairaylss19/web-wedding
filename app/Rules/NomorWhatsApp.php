<?php

namespace App\Rules;

use App\Services\WhatsAppService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Nomor WhatsApp Indonesia (format 628...). Opsional memastikan nomornya terdaftar di WhatsApp.
 *
 * $cekAktif: true/false memaksa, null mengikuti config ikes.wa.cek_aktif. Hanya nomor yang DIPASTIKAN tidak
 * terdaftar yang ditolak; bila gateway tidak bisa dihubungi, nomor diterima (fail-open).
 */
class NomorWhatsApp implements ValidationRule
{
    public function __construct(private readonly ?bool $cekAktif = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $wa = app(WhatsAppService::class);

        if (! $wa->formatValid((string) $value)) {
            $fail('Masukkan nomor WhatsApp yang valid (contoh: 0812-3456-7890).');
            return;
        }

        $periksa = $this->cekAktif ?? (bool) config('ikes.wa.cek_aktif');
        if ($periksa && $wa->cekAktif((string) $value) === false) {
            $fail('Nomor ini tidak terdaftar di WhatsApp. Periksa kembali nomor Anda.');
        }
    }
}
