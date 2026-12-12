<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu notifikasi in-app untuk pelanggan atau admin (tahap 5E). Dibuat hanya lewat App\Services\NotifikasiService.
 *
 * Kotak masuk admin bersifat bersama: admin_id NULL berarti notifikasi untuk semua admin, dan satu admin yang menandainya
 * dibaca menandainya dibaca untuk semua (pemilik usaha biasanya satu, dan admin lain berbagi antrean yang sama).
 */
class NotifikasiPesanan extends Model
{
    protected $table = 'notifikasi_pesanan';
    protected $guarded = [];
    protected $casts = ['dibaca_pada' => 'datetime'];

    public const TIPE_PELANGGAN = 'pelanggan';
    public const TIPE_ADMIN = 'admin';

    public const JENIS_DISKUSI = 'diskusi';
    public const JENIS_RESCHEDULE = 'reschedule';
    public const JENIS_PEMBATALAN = 'pembatalan';
    public const JENIS_AUTO_RELEASE = 'auto_release';
    public const JENIS_MILESTONE = 'milestone';
    public const JENIS_STATUS = 'status_pesanan';
    public const JENIS_PEMBAYARAN = 'pembayaran';
    public const JENIS_PENGINGAT = 'pengingat_soft_lock';
    public const JENIS_PESANAN_BARU = 'pesanan_baru';

    /** Jenis -> [ikon, label singkat] untuk tampilan daftar. */
    public const JENIS = [
        self::JENIS_DISKUSI => ['💬', 'Diskusi'],
        self::JENIS_RESCHEDULE => ['📅', 'Reschedule'],
        self::JENIS_PEMBATALAN => ['🚫', 'Pembatalan'],
        self::JENIS_AUTO_RELEASE => ['⏳', 'Pelepasan Otomatis'],
        self::JENIS_MILESTONE => ['✅', 'Kesiapan Acara'],
        self::JENIS_STATUS => ['📋', 'Status Pesanan'],
        self::JENIS_PEMBAYARAN => ['💳', 'Pembayaran'],
        self::JENIS_PENGINGAT => ['⏰', 'Pengingat'],
        self::JENIS_PESANAN_BARU => ['🆕', 'Pesanan Baru'],
    ];

    public function pemesanan() { return $this->belongsTo(Pemesanan::class)->withTrashed(); }
    public function pelanggan() { return $this->belongsTo(Pelanggan::class); }
    public function admin()     { return $this->belongsTo(Admin::class); }

    public function sudahDibaca(): bool { return $this->dibaca_pada !== null; }

    public function ikon(): string { return self::JENIS[$this->jenis][0] ?? '🔔'; }
    public function labelJenis(): string { return self::JENIS[$this->jenis][1] ?? 'Notifikasi'; }

    /** Notifikasi milik satu akun pelanggan (tidak pernah mencakup notifikasi admin atau pelanggan lain). */
    public function scopeUntukPelanggan($q, int|string $pelangganId)
    {
        return $q->where('tipe_penerima', self::TIPE_PELANGGAN)->where('pelanggan_id', $pelangganId);
    }

    /** Notifikasi admin: kotak masuk bersama (admin_id NULL) ditambah yang ditujukan khusus ke admin ini. */
    public function scopeUntukAdmin($q, int|string|null $adminId = null)
    {
        return $q->where('tipe_penerima', self::TIPE_ADMIN)
            ->where(fn ($w) => $w->whereNull('admin_id')->when($adminId !== null, fn ($x) => $x->orWhere('admin_id', $adminId)));
    }

    public function scopeBelumDibaca($q) { return $q->whereNull('dibaca_pada'); }

    /** Terbaru di atas; id sebagai pemisah agar urutan pasti untuk notifikasi pada detik yang sama. */
    public function scopeTerbaru($q) { return $q->orderByDesc('created_at')->orderByDesc('id'); }

    /**
     * URL tujuan yang aman untuk dialihkan: hanya path di dalam aplikasi ("/..."), bukan alamat luar ("//host", "https://...").
     * Notifikasi hanya dibuat server, tetapi pemeriksaan ini menjaga agar data yang keliru tidak pernah menjadi open redirect.
     */
    public function urlAman(): ?string
    {
        $u = (string) $this->url;

        return str_starts_with($u, '/') && ! str_starts_with($u, '//') && ! str_contains($u, '\\') && ! preg_match('/[\r\n]/', $u) ? $u : null;
    }
}
