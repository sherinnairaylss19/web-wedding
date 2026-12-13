<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DetailPemesanan extends Model
{
    protected $table = 'detail_pemesanan';
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = ['custom_benefits' => 'array', 'rincian_harga' => 'array', 'penyesuaian' => 'integer'];

    public function layanan() { return $this->belongsTo(Layanan::class); }

    /** Teks selisih harga benefit, mis. "+ Rp 500.000" atau "− Rp 200.000"; null bila tidak ada. */
    public function penyesuaianTeks(): ?string
    {
        $n = (int) $this->penyesuaian;

        return $n === 0 ? null : ($n > 0 ? '+ ' : '− ') . rupiah(abs($n));
    }

    /** Baris ini memuat item di luar katalog dan admin belum menetapkan harganya. */
    public function perluPenawaran(): bool { return (bool) ($this->rincian_harga['perlu_penawaran'] ?? false); }

    public function scopeMenungguPenawaran($q) { return $q->where('rincian_harga->perlu_penawaran', true); }

    /** Berbeda dari katalog saat memesan (termasuk dikosongkan). Tetap true setelah harga ditetapkan. */
    public function benefitDiubah(): bool { return $this->custom_benefits !== null; }

    /** Benefit yang berlaku: pilihan klien, atau potret katalog saat memesan. Pesanan lama tanpa potret: []. */
    public function benefitFinal(): array { return $this->custom_benefits ?? $this->rincian_harga['benefit_katalog'] ?? []; }

    public function benefitDitambah(): array { return $this->benefitDiubah() ? ($this->rincian_harga['ditambah'] ?? []) : []; }

    public function benefitDihapus(): array { return $this->benefitDiubah() ? ($this->rincian_harga['dihapus'] ?? []) : []; }
}
