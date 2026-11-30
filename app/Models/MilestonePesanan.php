<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu tahapan persiapan acara milik satu pesanan (checklist kesiapan / lini masa status pelanggan).
 * Pelanggan hanya melihat; pengelolaan oleh admin dikerjakan di tahap 5F-2.
 */
class MilestonePesanan extends Model
{
    protected $table = 'milestone_pesanan';
    protected $guarded = [];
    protected $casts = [
        'urutan' => 'integer',
        'selesai' => 'boolean',
        'selesai_pada' => 'datetime',
    ];

    public function pemesanan() { return $this->belongsTo(Pemesanan::class)->withTrashed(); }

    /** Urutan lini masa; seri sama diurutkan menurut id agar hasilnya selalu stabil. */
    public function scopeUrut($q) { return $q->orderBy('urutan')->orderBy('id'); }
}
