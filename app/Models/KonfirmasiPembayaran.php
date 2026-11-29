<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Bukti transfer yang dikirim klien (Virtual Account atau transfer manual via WhatsApp) dan menunggu verifikasi admin.
 * Belum dihitung sebagai pembayaran: hanya setelah diterima admin, baris Pembayaran dibuat dan ditautkan lewat
 * pembayaran_id, sehingga terbayar(), status DP/Lunas, piutang, dan laporan keuangan tidak berubah sebelum diverifikasi.
 */
class KonfirmasiPembayaran extends Model
{
    protected $table = 'konfirmasi_pembayaran';
    protected $guarded = [];
    protected $casts = [
        'nominal' => 'integer',
        'tanggal_bayar' => 'date',
        'diverifikasi_pada' => 'datetime',
    ];

    /** Jenis pembayaran yang boleh dikonfirmasi pelanggan (sama dengan pembayaran.jenis_pembayaran). */
    public const JENIS = ['DP', 'Pelunasan'];

    public const MENUNGGU = 'Menunggu';
    public const DITERIMA = 'Diterima';
    public const DITOLAK = 'Ditolak';

    public function pemesanan() { return $this->belongsTo(Pemesanan::class)->withTrashed(); }
    public function pelanggan() { return $this->belongsTo(Pelanggan::class); }
    public function pembayaran() { return $this->belongsTo(Pembayaran::class)->withTrashed(); }
    public function verifikator() { return $this->belongsTo(Admin::class, 'diverifikasi_oleh'); }

    public function scopeMenunggu($q) { return $q->where('status', self::MENUNGGU); }
}
