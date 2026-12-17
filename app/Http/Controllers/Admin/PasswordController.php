<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\BatasPercobaanAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Ganti password admin yang sedang login (temuan T-1). Password lama WAJIB benar (field current_password); salah berulang dibatasi
 * per kombinasi email + IP (BatasPercobaanAdmin, aksi ganti_password) agar sesi yang terbajak tidak bisa menebak password lama.
 * Setelah berhasil: remember_token diputar dan perangkat lain dikeluarkan (Auth::logoutOtherDevices + middleware auth.session
 * pada grup admin), sedangkan sesi ini tetap masuk dengan ID sesi baru.
 */
class PasswordController extends Controller
{
    public function __construct(private readonly BatasPercobaanAdmin $batas) {}

    public function edit()
    {
        return view('admin.password');
    }

    public function update(Request $request)
    {
        $admin = $request->user();
        $min = (int) config('ikes.admin.password_min', 12);

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => [
                'required', 'string', 'max:64', 'confirmed', 'different:current_password',
                function (string $atribut, mixed $nilai, \Closure $gagal) use ($min) {
                    $nilai = (string) $nilai;
                    if (mb_strlen($nilai) < $min) {
                        $gagal("Password baru minimal {$min} karakter.");
                    } elseif (! preg_match('/\p{Lu}/u', $nilai) || ! preg_match('/\p{Ll}/u', $nilai) || ! preg_match('/\d/', $nilai)) {
                        $gagal('Password baru harus mengandung huruf besar, huruf kecil, dan angka.');
                    }
                },
            ],
        ], [
            'current_password.required' => 'Password lama wajib diisi.',
            'password.required' => 'Password baru wajib diisi.',
            'password.max' => 'Password baru maksimal 64 karakter.',
            'password.confirmed' => 'Konfirmasi password baru tidak sama.',
            'password.different' => 'Password baru harus berbeda dari password lama.',
        ]);

        // Verifikasi password lama secara eksplisit agar kegagalannya bisa dihitung dan dikunci.
        if ($this->batas->terkunci('ganti_password', $request, $admin->email)) {
            throw ValidationException::withMessages(['current_password' => $this->batas->pesan('ganti_password', $request, $admin->email)]);
        }
        if (! Hash::check($data['current_password'], $admin->getAuthPassword())) {
            $this->batas->catat('ganti_password', $request, $admin->email);

            throw ValidationException::withMessages(['current_password' => 'Password lama salah.']);
        }
        $this->batas->bersihkan('ganti_password', $request, $admin->email);

        // Hash::make eksplisit (bcrypt sesuai config hashing); cast 'hashed' pada model tidak meng-hash ulang nilai yang sudah berupa hash.
        $admin->forceFill(['password' => Hash::make($data['password'])]);
        $admin->setRememberToken(Str::random(60));
        $admin->save();

        Auth::logoutOtherDevices($data['password']);
        $request->session()->regenerate();

        Log::info('Password admin diganti.', ['admin_id' => $admin->getKey(), 'ip' => $request->ip()]);

        return redirect()->route('admin.password.edit')
            ->with('ok', 'Password berhasil diganti. Perangkat lain yang sedang masuk telah dikeluarkan.');
    }
}
