<?php

namespace App\Services;

use App\Mail\AdminPesananMail;
use App\Models\{PengajuanReschedule, Pemesanan};
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Email notifikasi ke admin (config ikes.admin_email). Notifikasi in-app tetap ditangani NotifikasiService.
 * Dipanggil SESUDAH transaksi utama selesai; kegagalan kirim hanya dicatat di log dan tidak pernah dilempar.
 */
class EmailAdminService
{
    public function pesananBaru(Pemesanan $p): void
    {
        $this->kirim($p);
    }

    public function rescheduleDiajukan(Pemesanan $p, PengajuanReschedule $r): void
    {
        $this->kirim($p, $r);
    }

    private function kirim(Pemesanan $p, ?PengajuanReschedule $r = null): void
    {
        try {
            $p->loadMissing('klien', 'detail.layanan');
            Mail::to(config('ikes.admin_email', 'ekimaulana102@gmail.com'))->send(new AdminPesananMail($p, $r));
        } catch (Throwable $e) {
            Log::error('Gagal mengirim email notifikasi admin.', [
                'kode' => $p->kode,
                'jenis' => $r ? 'reschedule' : 'pesanan_baru',
                'galat' => $e->getMessage(),
            ]);
        }
    }
}
