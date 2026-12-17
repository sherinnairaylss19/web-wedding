<?php

namespace App\Http\Controllers;

use App\Models\Pelanggan;
use App\Rules\NomorWhatsApp;
use App\Services\BatasPercobaanAuth;
use App\Services\EmailAkunPelangganService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class PelangganAuthController extends Controller
{
    /** Kunci session tujuan awal; ditulis oleh middleware PelangganAuth. */
    private const TUJUAN = 'pelanggan.intended';

    /** Hash cadangan untuk menyamakan waktu pemeriksaan password saat email tidak dikenal (anti enumerasi lewat waktu respons). */
    private static ?string $hashPalsu = null;

    public function __construct(
        private readonly BatasPercobaanAuth $batas,
        private readonly EmailAkunPelangganService $email,
    ) {}

    /**
     * Tujuan setelah masuk: halaman yang tadi dituju (mis. /pemesanan?layanan=3 atau /akun#diskusi-pesanan),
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

    /** Email dinormalkan (huruf kecil, tanpa spasi tepi) sebelum validasi, agar kunci pembatas dan pencarian akun selalu konsisten. */
    private function normalisasiEmail(Request $request): string
    {
        $email = Str::lower(trim((string) $request->input('email')));
        $request->merge(['email' => $email]);

        return $email;
    }

    private function hashPalsu(): string
    {
        return self::$hashPalsu ??= Hash::make(Str::random(40));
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
        $email = $this->normalisasiEmail($request);
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if ($this->batas->terkunci('login', $request, $email)) {
            return back()->withErrors(['email' => $this->batas->pesan('login', $request, $email)])->onlyInput('email');
        }

        $pelanggan = Pelanggan::where('email', $email)->first();

        // Pemeriksaan password selalu dijalankan (pada hash cadangan bila email tidak dikenal): waktu respons tidak membedakan
        // email terdaftar dari yang tidak, dan pesan galatnya satu untuk email salah maupun password salah.
        $cocok = Hash::check((string) $data['password'], $pelanggan?->password ?: $this->hashPalsu());

        if (! $pelanggan || ! $cocok) {
            $this->batas->catat('login', $request, $email);

            return back()->withErrors(['email' => 'Email atau password salah.'])->onlyInput('email');
        }

        // Password benar tetapi email belum diverifikasi: belum login. Hanya pemegang password yang melihat pesan ini.
        if (config('ikes.auth.wajib_verifikasi') && ! $pelanggan->hasVerifiedEmail()) {
            return redirect()->route('pelanggan.verifikasi.notice')
                ->with('info', 'Email Anda belum diverifikasi. Klik tautan di email verifikasi, atau minta tautan baru di bawah.')
                ->with('verifikasi.email', $email);
        }

        $this->batas->bersihkan('login', $request, $email);
        Auth::guard('pelanggan')->login($pelanggan, $request->boolean('remember'));
        $request->session()->regenerate();

        return redirect()->to($this->tujuan($request));
    }

    public function showRegister()
    {
        if (Auth::guard('pelanggan')->check()) {
            return redirect()->route('akun');
        }

        return view('pelanggan.register');
    }

    /**
     * Daftar. Respons SAMA untuk email baru maupun yang sudah terdaftar (tanpa galat "email sudah dipakai"):
     * email baru menerima tautan verifikasi, email lama menerima pemberitahuan "sudah terdaftar". Pendaftar tidak otomatis
     * login; ia login setelah verifikasi, dan tujuan awalnya (mis. form pemesanan) tetap tersimpan di session.
     */
    public function register(Request $request)
    {
        $email = $this->normalisasiEmail($request);
        $data = $request->validate([
            'nama' => 'required|string|max:100',
            'email' => 'required|email|max:255',
            'no_hp' => ['required', new NomorWhatsApp()],
            'password' => 'required|min:8|confirmed',
        ]);

        if ($this->batas->terkunci('daftar', $request, $email)) {
            return back()->withErrors(['email' => $this->batas->pesan('daftar', $request, $email)])->onlyInput('nama', 'email', 'no_hp');
        }
        $this->batas->catat('daftar', $request, $email);

        $ada = Pelanggan::where('email', $email)->first();
        $baru = null;

        if (! $ada) {
            try {
                $baru = Pelanggan::create([
                    'nama' => $data['nama'],
                    'email' => $email,
                    'no_hp' => trim($data['no_hp']),
                    'password' => Hash::make($data['password']),
                ]);
            } catch (UniqueConstraintViolationException) {
                // Pendaftaran lain dengan email sama menang balapan: perlakukan sebagai email yang sudah terdaftar.
                $ada = Pelanggan::where('email', $email)->first();
            }
        }

        if ($baru) {
            $this->email->kirimVerifikasi($baru);
        } elseif ($ada) {
            Hash::make($data['password']); // samakan beban waktu dengan jalur akun baru
            $this->email->kirimSudahTerdaftar($ada);
        }

        return redirect()->route('pelanggan.verifikasi.notice')
            ->with('ok', EmailAkunPelangganService::PESAN_VERIFIKASI)
            ->with('verifikasi.email', $email);
    }

    public function logout(Request $request)
    {
        Auth::guard('pelanggan')->logout();
        $request->session()->regenerateToken();
        return redirect('/');
    }
}
