<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Item tambahan (add-on) berharga dari katalog. Harga pesanan lama tidak ikut berubah: sudah dipotret di rincian_harga. */
class ItemTambahan extends Model
{
    public const SATUAN_TETAP = 'tetap';
    public const SATUAN_PER_PORSI = 'per_porsi';

    public const SATUAN = [
        self::SATUAN_TETAP => 'Nominal tetap',
        self::SATUAN_PER_PORSI => 'Per porsi/box',
    ];

    protected $table = 'item_tambahan';
    protected $guarded = [];
    protected $casts = ['aktif' => 'boolean', 'harga' => 'integer', 'urutan' => 'integer'];

    public function scopeAktif($q) { return $q->where('aktif', true); }

    public function scopeUrut($q) { return $q->orderBy('urutan')->orderBy('id'); }

    public function berlakuUntuk(Layanan $l): bool { return $this->kategori === null || $this->kategori === $l->kategori; }
}
