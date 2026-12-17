<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\BatasPercobaanAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    public function __construct(private readonly BatasPercobaanAdmin $batas) {}

    public function showLogin() { return view('admin.login'); }

    /**
     * Login admin. Lapisan 1: throttle IP kasar di routes/web.php. Lapisan 2 (di sini): batas percobaan GAGAL per kombinasi
     * email + IP (config ikes.admin.batas.login). Saat terkunci, password yang benar pun ditolak sampai jendela berakhir; login
     * berhasil menghapus hitungan. Validasi bentuk (email/password kosong) tidak dihitung sebagai percobaan.
     */
    public function login(Request $request)
    {
        $c = $request->validate(['email' => 'required|email', 'password' => 'required']);
        $email = $c['email'];

        if ($this->batas->terkunci('login', $request, $email)) {
            return back()->withInput($request->only('email'))->withErrors(['email' => $this->batas->pesan('login', $request, $email)]);
        }

        if (!Auth::attempt($c, $request->boolean('remember'))) {
            $this->batas->catat('login', $request, $email);
            if ($this->batas->terkunci('login', $request, $email)) {
                Log::warning('Login admin dikunci sementara setelah terlalu banyak percobaan gagal.', ['ip' => $request->ip()]);
            }

            return back()->withInput($request->only('email'))->withErrors(['email' => 'Email atau password salah. Silakan isi ulang.']);
        }

        $this->batas->bersihkan('login', $request, $email);
        $request->session()->regenerate();
        return redirect()->intended(route('admin.dashboard'));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('admin.login');
    }
}
