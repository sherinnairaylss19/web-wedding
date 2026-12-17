<?php

namespace App\Services;

use App\Mail\AkunSudahTerdaftarMail;
use App\Mail\ResetPasswordPelangganMail;
use App\Mail\VerifikasiEmailPelangganMail;
use App\Models\Pelanggan;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Email akun pelanggan: verifikasi email, tautan reset password, dan pemberitahuan "akun sudah terdaftar".
 *
 * Kegagalan kirim (mis. SMTP putus) hanya dicatat di log dan tidak pernah dilempar: respons ke pengguna harus sama
 * apa pun hasil pengiriman, kalau tidak kegagalan itu menjadi celah enumerasi email. Verifikasi memakai EMAIL saja,
 * bukan WhatsApp: tautan yang dikirim lewat WA hanya membuktikan penerima menguasai nomor itu, bukan emailnya.
 */
class EmailAkunPelangganService
{
    /** Respons netral pendaftaran / kirim ulang verifikasi: identik untuk email baru, sudah terdaftar, maupun tak dikenal. */
    public const PESAN_VERIFIKASI = 'Jika data Anda valid, kami telah mengirim email berisi tautan verifikasi. '
        . 'Periksa kotak masuk dan folder spam Anda, lalu klik tautan di dalamnya.';

    /** Respons netral permintaan reset password: identik untuk email terdaftar maupun tidak. */
    public const PESAN_RESET = 'Jika email tersebut terdaftar, kami telah mengirim tautan untuk mengatur ulang password. '
        . 'Periksa kotak masuk dan folder spam Anda.';

    /** Tautan verifikasi bertanda tangan, berlaku ikes.auth.verifikasi_menit menit. */
    public function tautanVerifikasi(Pelanggan $pelanggan): string
    {
        return URL::temporarySignedRoute(
            'pelanggan.verifikasi.verify',
            now()->addMinutes($this->menitVerifikasi()),
            ['id' => $pelanggan->getKey(), 'hash' => sha1($pelanggan->getEmailForVerification())],
        );
    }

    public function kirimVerifikasi(Pelanggan $pelanggan): void
    {
        $this->kirim($pelanggan, new VerifikasiEmailPelangganMail(
            $pelanggan, $this->tautanVerifikasi($pelanggan), $this->menitVerifikasi(),
        ), 'verifikasi');
    }

    /** Pemilik email yang sudah terdaftar diberi tahu; ini menggantikan pesan galat "email sudah dipakai" di layar. */
    public function kirimSudahTerdaftar(Pelanggan $pelanggan): void
    {
        $this->kirim($pelanggan, new AkunSudahTerdaftarMail($pelanggan), 'sudah_terdaftar');
    }

    public function kirimResetPassword(Pelanggan $pelanggan, string $token): void
    {
        $tautan = route('pelanggan.password.reset', ['token' => $token, 'email' => $pelanggan->getEmailForPasswordReset()]);
        $menit = (int) config('auth.passwords.pelanggans.expire', 60);

        $this->kirim($pelanggan, new ResetPasswordPelangganMail($pelanggan, $tautan, $menit), 'reset_password');
    }

    private function menitVerifikasi(): int
    {
        return max(1, (int) config('ikes.auth.verifikasi_menit', 60));
    }

    private function kirim(Pelanggan $pelanggan, Mailable $mail, string $jenis): void
    {
        try {
            Mail::to($pelanggan->email)->send($mail);
        } catch (Throwable $e) {
            Log::error('Gagal mengirim email akun pelanggan.', [
                'pelanggan_id' => $pelanggan->getKey(),
                'jenis' => $jenis,
                'galat' => $e->getMessage(),
            ]);
        }
    }
}
