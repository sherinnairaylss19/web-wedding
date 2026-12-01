<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu pesan dalam kotak diskusi sebuah pesanan (pelanggan <-> admin).
 *
 * Hanya 'isi' yang boleh diisi massal. pemesanan_id, pengirim_peran, pelanggan_id, dan admin_id selalu ditetapkan
 * server (App\Services\DiskusiPesananService) dari rute dan sesi login, jadi tidak pernah bisa dimanipulasi lewat request body.
 */
class DiskusiPesanan extends Model
{
    protected $table = 'diskusi_pesanan';
    protected $fillable = ['isi'];

    public const PERAN_PELANGGAN = 'pelanggan';
    public const PERAN_ADMIN = 'admin';

    public function pemesanan() { return $this->belongsTo(Pemesanan::class)->withTrashed(); }
    public function pelanggan() { return $this->belongsTo(Pelanggan::class); }
    public function admin()     { return $this->belongsTo(Admin::class); }

    public function dariPelanggan(): bool { return $this->pengirim_peran === self::PERAN_PELANGGAN; }
    public function dariAdmin(): bool     { return $this->pengirim_peran === self::PERAN_ADMIN; }

    /** Urutan kronologis: terlama di atas; id memastikan urutan stabil untuk pesan yang dikirim pada detik yang sama. */
    public function scopeUrut($q) { return $q->orderBy('created_at')->orderBy('id'); }
}
