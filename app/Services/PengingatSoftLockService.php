<?php

namespace App\Services;

use App\Mail\PengingatSoftLockMail;
use App\Models\Pemesanan;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Pengingat tenggat soft-lock DP (tahap 5E): pesanan yang masih menunggu bukti pembayaran DP dan tenggatnya sudah dekat
 * mendapat notifikasi in-app (dan, bila diaktifkan, email) sekali saja.
 *
 * Yang diingatkan = Pemesanan::sedangSoftLock() (menunggu DP, belum ada pembayaran atau bukti yang menunggu/diterima, tenggat belum
 * lewat) yang tertaut ke akun pelanggan dan tenggatnya jatuh dalam jendela pengingat. Pesanan yang sudah dibayar, sudah mengirim
 * bukti, atau sudah kedaluwarsa tidak ikut. Anti-duplikasi ada di NotifikasiService::pengingatSoftLock() (kunci_unik per pesanan dan
 * tenggat), jadi perintah boleh dijalankan sesering mungkin; email hanya dikirim bila notifikasinya baru dibuat.
 *
 * Jendela pengingat = config ikes.notifikasi.pengingat_soft_lock_jam (bawaan 6 jam sebelum tenggat), tetapi tidak lebih dari separuh
 * lama soft-lock agar pesanan yang baru dibuat tidak langsung diingatkan. Email (config ikes.notifikasi.email_pengingat) memakai
 * driver mail aplikasi: `log` di lokal menulis ke storage/logs tanpa layanan eksternal. Kegagalan kirim email hanya dilaporkan.
 */
class PengingatSoftLockService
{
    public function __construct(private NotifikasiService $notifikasi) {}

    /** Jendela pengingat dalam jam (0 = nonaktif). */
    public function jendelaJam(): float
    {
        $softLock = (float) config('ikes.pemesanan.soft_lock_jam');
        $jendela = (float) config('ikes.notifikasi.pengingat_soft_lock_jam');

        return $softLock > 0 && $jendela > 0 ? min($jendela, $softLock / 2) : 0.0;
    }

    /** Kirim pengingat untuk semua pesanan yang layak. Mengembalikan jumlah pengingat BARU yang dibuat. */
    public function kirimSemua(): int
    {
        $jam = $this->jendelaJam();
        if ($jam <= 0) {
            return 0;
        }

        $batas = now()->addMinutes((int) round($jam * 60));
        $dikirim = 0;

        Pemesanan::sedangSoftLock()
            ->whereNotNull('pelanggan_id')
            ->where('soft_lock_sampai', '<=', $batas)
            ->with('pelanggan', 'klien')
            ->orderBy('id')
            ->each(function (Pemesanan $p) use (&$dikirim) {
                if ($this->notifikasi->pengingatSoftLock($p)) {
                    $dikirim++;
                    $this->kirimEmail($p);
                }
            });

        return $dikirim;
    }

    /** Email opsional (nonaktif bawaan); hanya bila akun pelanggan punya email. Kegagalan tidak boleh menghentikan pengingat lain. */
    private function kirimEmail(Pemesanan $p): void
    {
        if (! config('ikes.notifikasi.email_pengingat') || blank($p->pelanggan?->email)) {
            return;
        }

        try {
            Mail::to($p->pelanggan->email)->send(new PengingatSoftLockMail($p));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
