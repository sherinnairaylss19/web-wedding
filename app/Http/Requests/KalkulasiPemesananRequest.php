<?php

namespace App\Http\Requests;

use App\Services\AturanPemesananService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Pratinjau harga: hanya memvalidasi items, dengan aturan yang sama persis seperti saat memesan. */
class KalkulasiPemesananRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('items')) {
            $this->merge(['items' => StorePemesananRequest::rapikanItems($this->input('items'))]);
        }
    }

    public function rules(): array
    {
        return StorePemesananRequest::aturanItems();
    }

    public function messages(): array
    {
        return StorePemesananRequest::pesanItems();
    }

    public function after(): array
    {
        return [function (Validator $v) {
            $items = $this->input('items');
            if (! $v->errors()->has('items') && is_array($items)) {
                $aturan = app(AturanPemesananService::class);
                if ($pesan = $aturan->pesanJikaWeddingGanda(collect($items)->pluck('layanan_id'))) {
                    $v->errors()->add('items', $pesan);
                }
            }
        }];
    }
}
