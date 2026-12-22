<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Satu tagihan Virtual Account dinamis dari gateway untuk satu pesanan (lihat migrasi create_transaksi_pembayaran_table).
 *
 * Belum dihitung sebagai pembayaran: baris Pembayaran baru dibuat oleh App\Services\PembayaranGatewayService setelah notifikasi
 * "berhasil" yang lolos semua pemeriksaan, lalu ditautkan lewat pembayaran_id.
 */
class TransaksiPembayaran extends Model
{
    protected $table = 'transaksi_pembayaran';
    protected $guarded = [];
    protected $casts = [
        'nominal' => 'integer',
        'kedaluwarsa_pada' => 'datetime',
        'dibayar_pada' => 'datetime',
        'ditinjau_pada' => 'datetime',
        'tanggal_dikembalikan' => 'date',
        'payload_terakhir' => 'array',
    ];

    public const MENUNGGU = 'Menunggu';
    public const DIBAYAR = 'Dibayar';
    public const KEDALUWARSA = 'Kedaluwarsa';
    public const DIBATALKAN = 'Dibatalkan';
    public const PERLU_DITINJAU = 'Perlu Ditinjau';
    /** Final: dana gateway sudah dikembalikan ke pelanggan di luar aplikasi (dicatat admin dari layar Transaksi VA). */
    public const DIKEMBALIKAN = 'Dikembalikan';

    public const STATUS = [self::MENUNGGU, self::DIBAYAR, self::KEDALUWARSA, self::DIBATALKAN, self::PERLU_DITINJAU, self::DIKEMBALIKAN];

    /** Bank yang boleh dipilih pelanggan untuk VA dinamis (sama dengan bank VA statis di toko). */
    public const BANK = ['BCA', 'BNI', 'BRI', 'MANDIRI'];

    /** Jenis yang boleh ditagih lewat VA (sama dengan pembayaran.jenis_pembayaran). */
    public const JENIS = KonfirmasiPembayaran::JENIS;

    public function pemesanan() { return $this->belongsTo(Pemesanan::class)->withTrashed(); }
    public function pembayaran() { return $this->belongsTo(Pembayaran::class)->withTrashed(); }
    public function peninjau() { return $this->belongsTo(Admin::class, 'ditinjau_oleh'); }

    /** Batas akhir VA sudah lewat pada saat $saat (bawaan: sekarang). */
    public function sudahKedaluwarsa(?\DateTimeInterface $saat = null): bool
    {
        $saat = $saat ? Carbon::instance($saat) : now();

        return $this->kedaluwarsa_pada !== null && $this->kedaluwarsa_pada->lt($saat);
    }

    /** Masih menunggu pembayaran dan belum lewat batas kedaluwarsa. */
    public function masihAktif(): bool
    {
        return $this->status === self::MENUNGGU && ! $this->sudahKedaluwarsa();
    }

    /** Tagihan yang masih bisa dibayar: status Menunggu dan belum lewat kedaluwarsa_pada. */
    public function scopeAktif($q)
    {
        return $q->where('status', self::MENUNGGU)->where('kedaluwarsa_pada', '>', now());
    }

    public function scopePerluDitinjau($q) { return $q->where('status', self::PERLU_DITINJAU); }
}
