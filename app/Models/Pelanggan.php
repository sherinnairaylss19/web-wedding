<?php

namespace App\Models;

use App\Services\EmailAkunPelangganService;
use Illuminate\Foundation\Auth\User as Authenticatable;

class Pelanggan extends Authenticatable
{
    protected $fillable = ['nama', 'email', 'no_hp', 'password'];
    protected $hidden = ['password', 'remember_token'];

    /** email_verified_at sengaja tidak mass-assignable: hanya diisi lewat markEmailAsVerified() (tautan verifikasi / reset password). */
    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime'];
    }

    /** Pemesanan yang dibuat akun ini (aturan: satu pemesanan aktif pada satu waktu). */
    public function pemesanan() { return $this->hasMany(Pemesanan::class); }
    public function testimoni() { return $this->hasMany(Testimoni::class); }

    /**
     * Dipanggil broker password 'pelanggans'. Menggantikan notifikasi bawaan Laravel (yang butuh trait Notifiable dan route
     * 'password.reset' yang tidak ada di aplikasi ini) dengan email berbahasa Indonesia ke route pelanggan.password.reset.
     */
    public function sendPasswordResetNotification($token): void
    {
        app(EmailAkunPelangganService::class)->kirimResetPassword($this, (string) $token);
    }

    /**
     * Nomor WhatsApp dalam format internasional yang rapi (+62 812-3456-7890), atau null bila belum diisi.
     * Nomor sudah divalidasi formatnya (App\Rules\NomorWhatsApp) saat disimpan.
     */
    public function noHpTerformat(): ?string
    {
        if (blank($this->no_hp)) {
            return null;
        }

        $sisa = substr(normalisasi_hp($this->no_hp), 2); // buang kode negara 62
        return '+62 ' . preg_replace('/^(\d{3})(\d{4})(\d+)$/', '$1-$2-$3', $sisa);
    }
}
