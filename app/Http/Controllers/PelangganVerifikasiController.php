<?php

namespace App\Http\Controllers;

use App\Models\Pelanggan;
use App\Services\BatasPercobaanAuth;
use App\Services\EmailAkunPelangganService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Verifikasi email akun pelanggan: halaman "cek email Anda", tautan verifikasi bertanda tangan, dan kirim ulang tautan.
 * Kirim ulang selalu dijawab dengan pesan yang sama (anti enumerasi) dan dibatasi per email + IP.
 */
class PelangganVerifikasiController extends Controller
{
    public function __construct(
        private readonly BatasPercobaanAuth $batas,
        private readonly EmailAkunPelangganService $email,
    ) {}

    public function notice()
    {
        return view('pelanggan.verifikasi-menunggu');
    }

    /** Rute ini bermiddleware 'signed': tanda tangan salah atau kedaluwarsa sudah ditolak 403 sebelum sampai di sini. */
    public function verify(int $id, string $hash)
    {
        $pelanggan = Pelanggan::find($id);

        if (! $pelanggan || ! hash_equals(sha1($pelanggan->getEmailForVerification()), $hash)) {
            abort(403);
        }

        if (! $pelanggan->hasVerifiedEmail()) {
            $pelanggan->markEmailAsVerified();
        }

        return redirect()->route('pelanggan.login')->with('ok', 'Email Anda sudah terverifikasi. Silakan login.');
    }

    public function kirimUlang(Request $request)
    {
        $email = Str::lower(trim((string) $request->input('email')));
        $request->merge(['email' => $email]);
        $request->validate(['email' => 'required|email|max:255']);

        if ($this->batas->terkunci('kirim_ulang', $request, $email)) {
            return back()->withErrors(['email' => $this->batas->pesan('kirim_ulang', $request, $email)])->onlyInput('email');
        }
        $this->batas->catat('kirim_ulang', $request, $email);

        $pelanggan = Pelanggan::where('email', $email)->first();
        if ($pelanggan) {
            $pelanggan->hasVerifiedEmail()
                ? $this->email->kirimSudahTerdaftar($pelanggan)
                : $this->email->kirimVerifikasi($pelanggan);
        }

        return redirect()->route('pelanggan.verifikasi.notice')
            ->with('ok', EmailAkunPelangganService::PESAN_VERIFIKASI)
            ->with('verifikasi.email', $email);
    }
}
