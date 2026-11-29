<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Testimoni extends Model
{
    protected $table = 'testimoni';
    protected $guarded = [];

    public const STATUS_MENUNGGU = 'Menunggu';
    public const STATUS_TAMPIL = 'Tampil';
    public const STATUS_DISEMBUNYIKAN = 'Disembunyikan';

    /** Semua status yang sah (dipakai validasi moderasi admin dan filter daftar). */
    public const STATUS_SEMUA = [self::STATUS_MENUNGGU, self::STATUS_TAMPIL, self::STATUS_DISEMBUNYIKAN];

    /** Nama cadangan bila data klien tidak tersedia (mis. relasi hilang pada data lama). */
    public const NAMA_CADANGAN = "Klien Ike's Gallery";

    protected static function booted(): void
    {
        // Pengaman terakhir di level model: testimoni tidak boleh menautkan akun yang BUKAN pemilik pesanannya. Testimoni lama /
        // seeder tanpa akun (pelanggan_id kosong) dan pesanan lama tanpa akun tetap diperbolehkan agar data lama tidak rusak.
        static::creating(function (Testimoni $t) {
            if ($t->pelanggan_id === null || ! $t->pemesanan_id) {
                return;
            }
            $pemilik = Pemesanan::withTrashed()->whereKey($t->pemesanan_id)->value('pelanggan_id');
            if ($pemilik !== null && (int) $pemilik !== (int) $t->pelanggan_id) {
                throw new \DomainException('Testimoni hanya boleh ditulis oleh pemilik pesanan.');
            }
        });
    }

    public function pemesanan() { return $this->belongsTo(Pemesanan::class)->withTrashed(); }
    /** Akun yang menulis testimoni (NULL untuk testimoni lama sebelum relasi ini ada). */
    public function pelanggan() { return $this->belongsTo(Pelanggan::class); }
    public function scopeTampil($q) { return $q->where('status_tampil', self::STATUS_TAMPIL); }

    /** Nama klien pemilik pesanan; aman bila relasi pesanan / klien tidak ada. Selalu cetak dengan {{ }} agar di-escape. */
    public function namaKlien(): string
    {
        $nama = trim((string) $this->pemesanan?->klien?->nama);

        return $nama !== '' ? $nama : self::NAMA_CADANGAN;
    }

    /** Maksimal dua huruf awal nama klien untuk avatar. */
    public function inisial(): string
    {
        return \Illuminate\Support\Str::of($this->namaKlien())->explode(' ')->filter()->take(2)
            ->map(fn ($w) => \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($w, 0, 1)))->implode('');
    }

    /** Penjelasan status untuk PELANGGAN (bukan admin): apa artinya bagi testimoni yang sudah ia kirim. */
    public function keteranganPelanggan(): string
    {
        return match ($this->status_tampil) {
            self::STATUS_TAMPIL => 'Sudah disetujui dan tampil di halaman publik.',
            self::STATUS_DISEMBUNYIKAN => 'Saat ini tidak ditampilkan di halaman publik.',
            default => 'Sedang ditinjau admin. Testimoni akan tampil di halaman publik setelah disetujui.',
        };
    }

    /** URL foto bukti (disimpan di disk "public"); null jika klien tidak melampirkan foto. */
    public function getFotoUrlAttribute(): ?string
    {
        // asset() mengikuti alamat yang sedang dibuka di browser, jadi tidak bergantung pada APP_URL
        return $this->foto ? asset('storage/'.$this->foto) : null;
    }
}
