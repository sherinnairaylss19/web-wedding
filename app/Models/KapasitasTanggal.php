<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pengecualian kapasitas untuk satu tanggal acara (lihat migrasi create_kapasitas_tanggal_table). Dipakai AturanPemesananService
 * sebagai pengganti config ikes.pemesanan.maks_per_tanggal pada tanggal tersebut. Cari berdasarkan tanggal dengan whereDate()
 * (kolom bertipe date, sama seperti Pemesanan.tanggal_acara); jangan memakai updateOrCreate pada kolom tanggal.
 */
class KapasitasTanggal extends Model
{
    protected $table = 'kapasitas_tanggal';
    protected $guarded = [];
    protected $casts = ['tanggal' => 'date', 'maks' => 'integer'];

    public function admin() { return $this->belongsTo(Admin::class, 'diatur_oleh'); }

    /** Tanggal ditutup bagi pemesanan baru (kapasitas 0). */
    public function ditutup(): bool { return (int) $this->maks === 0; }
}
