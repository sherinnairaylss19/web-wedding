<?php

namespace App\Http\Controllers;

use App\Models\Pelanggan;
use App\Services\BatasPercobaanAuth;
use App\Services\EmailAkunPelangganService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lupa dan reset password akun pelanggan (broker 'pelanggans', tabel pelanggan_password_reset_tokens).
 *
 * Anti enumerasi: permintaan tautan selalu dijawab dengan pesan yang sama (email terdaftar, tidak terdaftar, atau terkena
 * jeda broker), dan reset yang gagal selalu memakai satu pesan galat (token salah, kedaluwarsa, atau email tidak dikenal).
 */
class PelangganPasswordController extends Controller
{
    public function __construct(private readonly BatasPercobaanAuth $batas) {}

    public function showLupa()
    {
        if (Auth::guard('pelanggan')->check()) {
            return redirect()->route('akun');
        }

        return view('pelanggan.lupa-password');
    }

    public function kirimLink(Request $request)
    {
        $email = $this->normalisasiEmail($request);
        $request->validate(['email' => 'required|email|max:255']);

        if ($this->batas->terkunci('lupa', $request, $email)) {
            return back()->withErrors(['email' => $this->batas->pesan('lupa', $request, $email)])->onlyInput('email');
        }
        $this->batas->catat('lupa', $request, $email);

        // Status broker sengaja diabaikan: RESET_USER tidak ada / RESET_THROTTLED (jeda 60 detik) hanya muncul untuk email
        // tertentu, sehingga menampilkannya akan membuka celah enumerasi.
        try {
            Password::broker('pelanggans')->sendResetLink(['email' => $email]);
        } catch (Throwable $e) {
            Log::error('Gagal memproses permintaan reset password pelanggan.', ['galat' => $e->getMessage()]);
        }

        return redirect()->route('pelanggan.password.request')->with('ok', EmailAkunPelangganService::PESAN_RESET);
    }

    public function showReset(Request $request, string $token)
    {
        return view('pelanggan.reset-password', [
            'token' => $token,
            'email' => Str::lower(trim((string) $request->query('email'))),
        ]);
    }

    public function reset(Request $request)
    {
        $email = $this->normalisasiEmail($request);
        $request->validate([
            'token' => 'required|string',
            'email' => 'required|email|max:255',
            'password' => 'required|min:8|confirmed',
        ]);

        if ($this->batas->terkunci('reset', $request, $email)) {
            return back()->withErrors(['email' => $this->batas->pesan('reset', $request, $email)])->onlyInput('email');
        }

        $status = Password::broker('pelanggans')->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (Pelanggan $pelanggan, string $password) {
                $pelanggan->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60), // sesi "ingat saya" di perangkat lain tidak berlaku lagi
                ])->save();

                // Tautan reset hanya sampai ke pemilik email, jadi menyelesaikannya sekaligus membuktikan emailnya.
                if (! $pelanggan->hasVerifiedEmail()) {
                    $pelanggan->markEmailAsVerified();
                }
            },
        );

        if ($status === Password::PASSWORD_RESET) {
            $this->batas->bersihkan('reset', $request, $email);

            return redirect()->route('pelanggan.login')->with('ok', 'Password berhasil diubah. Silakan login dengan password baru Anda.');
        }

        // Token salah, token kedaluwarsa, dan email tidak dikenal memakai pesan yang sama.
        $this->batas->catat('reset', $request, $email);

        return back()->withErrors(['email' => 'Tautan reset tidak valid atau sudah kedaluwarsa. Silakan minta tautan baru.'])->onlyInput('email');
    }

    private function normalisasiEmail(Request $request): string
    {
        $email = Str::lower(trim((string) $request->input('email')));
        $request->merge(['email' => $email]);

        return $email;
    }
}
