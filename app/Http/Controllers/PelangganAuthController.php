<?php

namespace App\Http\Controllers;

use App\Models\Pelanggan;
use App\Rules\NomorWhatsApp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class PelangganAuthController extends Controller
{
    /** Kunci session tujuan awal; ditulis oleh middleware PelangganAuth. */
    private const TUJUAN = 'pelanggan.intended';

    /**
     * Tujuan setelah masuk / daftar: halaman yang tadi dituju (mis. /pemesanan?layanan=3), atau halaman Akun Saya.
     * Hanya URL di domain ini yang diterima, supaya tidak bisa dipakai sebagai open redirect.
     */
    private function tujuan(Request $request): string
    {
        $url = (string) $request->session()->pull(self::TUJUAN, '');
        $host = $url !== '' ? parse_url($url, PHP_URL_HOST) : null;

        return ($host !== null && $host === $request->getHost()) ? $url : route('akun');
    }

    public function showLogin()
    {
        if (Auth::guard('pelanggan')->check()) {
            return redirect()->route('akun');
        }

        return view('pelanggan.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if (Auth::guard('pelanggan')->attempt($credentials, $request->boolean('remember'))) {
            $request->session()->regenerate();
            return redirect()->to($this->tujuan($request));
        }

        return back()->withErrors(['email' => 'Email atau password salah.'])->onlyInput('email');
    }

    public function showRegister()
    {
        if (Auth::guard('pelanggan')->check()) {
            return redirect()->route('akun');
        }

        return view('pelanggan.register');
    }

    public function register(Request $request)
    {
        $data = $request->validate([
            'nama' => 'required|string|max:100',
            'email' => 'required|email|unique:pelanggans,email',
            'no_hp' => ['required', new NomorWhatsApp()],
            'password' => 'required|min:8|confirmed',
        ]);

        $pelanggan = Pelanggan::create([
            'nama' => $data['nama'],
            'email' => $data['email'],
            'no_hp' => trim($data['no_hp']),
            'password' => Hash::make($data['password']),
        ]);

        Auth::guard('pelanggan')->login($pelanggan);
        $request->session()->regenerate();

        return redirect()->to($this->tujuan($request));
    }

    public function logout(Request $request)
    {
        Auth::guard('pelanggan')->logout();
        $request->session()->regenerateToken();
        return redirect('/');
    }
}
