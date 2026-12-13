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
     * Tujuan setelah masuk / daftar: halaman yang tadi dituju (mis. /pemesanan?layanan=3 atau /akun#diskusi-pesanan),
     * atau halaman Akun Saya. Hanya URL di domain ini atau path relatif lokal yang diterima (anti open redirect).
     */
    private function tujuan(Request $request): string
    {
        $url = trim((string) $request->session()->pull(self::TUJUAN, ''));
        if ($url === '') {
            return route('akun');
        }

        // Jika path relatif lokal (diawali satu slash '/')
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return $this->bersihkanFragment($url);
        }

        $host = parse_url($url, PHP_URL_HOST);
        if ($host !== null && strtolower($host) === strtolower($request->getHost())) {
            return $this->bersihkanFragment($url);
        }

        return route('akun');
    }

    /** Pastikan bagian #fragment hanya berisi karakter anchor yang aman (huruf, angka, tanda hubung, underscore). */
    private function bersihkanFragment(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return route('akun');
        }

        $path = $parts['path'] ?? '/';
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
        $fragment = '';

        if (isset($parts['fragment']) && preg_match('/^[A-Za-z0-9\-_]+$/', $parts['fragment']) === 1) {
            $fragment = '#' . $parts['fragment'];
        }

        return $path . $query . $fragment;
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