<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Permintaan pelanggan untuk memindahkan tanggal acara. Belum mengubah pemesanan: tanggal acara hanya berubah bila admin
 * memprosesnya. Berbeda dari RiwayatReschedule (perubahan yang sudah diterapkan admin).
 */
class PengajuanReschedule extends Model
{
    protected $table = 'pengajuan_reschedule';
    protected $guarded = [];
    protected $casts = [
        'tanggal_lama' => 'date',
        'tanggal_baru' => 'date',
        'diproses_pada' => 'datetime',
    ];

    public const MENUNGGU = 'Menunggu';
    public const DISETUJUI = 'Disetujui';
    public const DITOLAK = 'Ditolak';

    public function pemesanan() { return $this->belongsTo(Pemesanan::class)->withTrashed(); }
    public function pelanggan() { return $this->belongsTo(Pelanggan::class); }
    public function pemroses() { return $this->belongsTo(Admin::class, 'diproses_oleh'); }

    public function scopeMenunggu($q) { return $q->where('status', self::MENUNGGU); }
}
