<?php

namespace Tests\Feature;

use App\Models\Pelanggan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * Pembatas percobaan autentikasi pelanggan per KOMBINASI email + IP (App\Services\BatasPercobaanAuth).
 * Batas bawaan (config ikes.auth.batas): login 5, daftar 5, lupa 3, reset 5, kirim_ulang 3.
 */
class PelangganBatasPercobaanTest extends TestCase
{
    use RefreshDatabase;

    private const IP_LAIN = '10.20.30.40';

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false]);
        // Pembatas IP kasar di routes/web.php (throttle:10,1) dimatikan agar yang diuji murni pembatas email + IP di controller.
        $this->withoutMiddleware(ThrottleRequests::class);
        Mail::fake();
    }

    private function pelanggan(array $o = []): Pelanggan
    {
        $p = Pelanggan::create(array_merge([
            'nama' => 'Rina Wulandari', 'email' => 'rina@ikes.test',
            'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ], $o));
        $p->forceFill(['email_verified_at' => now()])->save();

        return $p;
    }

    /** Kirim $n login gagal untuk $email. */
    private function gagalLogin(string $email, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->post('/masuk', ['email' => $email, 'password' => 'salah-salah'])->assertSessionHasErrors('email');
        }
    }

    private function galat(): string
    {
        $e = session('errors');
        if (is_object($e)) {
            return (string) $e->first('email');
        }

        // Bentuk array (tas galat diserialisasi): ambil teks pertama.
        $daun = [];
        array_walk_recursive($e, function ($v) use (&$daun) {
            if (is_string($v) && $v !== ':message') {
                $daun[] = $v;
            }
        });

        return (string) ($daun[0] ?? '');
    }

    /* ---------- Login ---------- */

    public function test_login_terkunci_setelah_lima_gagal_walau_password_benar(): void
    {
        $p = $this->pelanggan();
        $this->gagalLogin($p->email, 5);

        $this->post('/masuk', ['email' => $p->email, 'password' => 'rahasia123'])->assertSessionHasErrors('email');

        $this->assertStringContainsString('Terlalu banyak percobaan', $this->galat());
        $this->assertGuest('pelanggan');
    }

    public function test_empat_gagal_belum_mengunci(): void
    {
        $p = $this->pelanggan();
        $this->gagalLogin($p->email, 4);

        $this->post('/masuk', ['email' => $p->email, 'password' => 'rahasia123'])->assertRedirect(route('akun'));

        $this->assertAuthenticated('pelanggan');
    }

    public function test_kunci_berlaku_per_kombinasi_email_dan_ip(): void
    {
        $a = $this->pelanggan();
        $b = $this->pelanggan(['email' => 'sari@ikes.test']);
        $this->gagalLogin($a->email, 5); // email A terkunci untuk IP bawaan (127.0.0.1)

        // Email yang sama dari IP lain: tidak terkunci.
        $this->withServerVariables(['REMOTE_ADDR' => self::IP_LAIN])
            ->post('/masuk', ['email' => $a->email, 'password' => 'rahasia123'])
            ->assertRedirect(route('akun'));
        $this->assertAuthenticatedAs($a, 'pelanggan');
    }

    public function test_email_lain_dari_ip_yang_sama_tidak_ikut_terkunci(): void
    {
        $a = $this->pelanggan();
        $b = $this->pelanggan(['email' => 'sari@ikes.test']);
        $this->gagalLogin($a->email, 5);

        $this->post('/masuk', ['email' => $b->email, 'password' => 'rahasia123'])->assertRedirect(route('akun'));

        $this->assertAuthenticatedAs($b, 'pelanggan');
    }

    public function test_penulisan_email_berbeda_huruf_memakai_kunci_yang_sama(): void
    {
        $p = $this->pelanggan();
        $this->gagalLogin($p->email, 5);

        $this->post('/masuk', ['email' => 'RINA@Ikes.Test', 'password' => 'rahasia123'])->assertSessionHasErrors('email');

        $this->assertStringContainsString('Terlalu banyak percobaan', $this->galat());
    }

    public function test_pesan_dan_respons_penguncian_sama_untuk_email_terdaftar_dan_tidak(): void
    {
        $p = $this->pelanggan();

        $this->gagalLogin($p->email, 5);
        $this->post('/masuk', ['email' => $p->email, 'password' => 'salah-salah']);
        $pesanTerdaftar = $this->galat();

        $this->gagalLogin('hantu@ikes.test', 5);
        $res = $this->post('/masuk', ['email' => 'hantu@ikes.test', 'password' => 'salah-salah']);
        $pesanTidak = $this->galat();

        $res->assertSessionHasErrors('email');
        $this->assertStringContainsString('Terlalu banyak percobaan', $pesanTidak);
        $this->assertSame($pesanTerdaftar, $pesanTidak);
    }

    public function test_pesan_gagal_biasa_sama_untuk_email_tidak_terdaftar_dan_password_salah(): void
    {
        $p = $this->pelanggan();

        $this->post('/masuk', ['email' => $p->email, 'password' => 'salah-salah']);
        $passwordSalah = $this->galat();
        $this->post('/masuk', ['email' => 'hantu@ikes.test', 'password' => 'salah-salah']);
        $emailAsing = $this->galat();

        $this->assertSame('Email atau password salah.', $passwordSalah);
        $this->assertSame($passwordSalah, $emailAsing);
    }

    public function test_login_berhasil_menghapus_hitungan_gagal(): void
    {
        $p = $this->pelanggan();

        $this->gagalLogin($p->email, 3);
        $this->post('/masuk', ['email' => $p->email, 'password' => 'rahasia123'])->assertRedirect(route('akun'));

        // Tanpa penghapusan, 3 + 3 = 6 gagal akan mengunci percobaan benar berikutnya.
        $this->gagalLogin($p->email, 3);
        $this->post('/masuk', ['email' => $p->email, 'password' => 'rahasia123'])->assertRedirect(route('akun'));
    }

    /* ---------- Daftar, lupa password, kirim ulang, reset ---------- */

    public function test_daftar_dibatasi_per_email_dan_ip(): void
    {
        $data = [
            'nama' => 'Sari Dewi', 'email' => 'sari@ikes.test', 'no_hp' => '0813-1111-2222',
            'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ];

        for ($i = 0; $i < 5; $i++) {
            $this->post('/daftar', $data)->assertSessionHasNoErrors();
        }
        $this->post('/daftar', $data)->assertSessionHasErrors('email');

        $this->assertStringContainsString('Terlalu banyak percobaan', $this->galat());
        $this->assertDatabaseCount('pelanggans', 1);

        // IP lain tidak terkena.
        $this->withServerVariables(['REMOTE_ADDR' => self::IP_LAIN])->post('/daftar', $data)->assertSessionHasNoErrors();
    }

    public function test_lupa_password_dibatasi_tiga_permintaan_per_email_dan_ip(): void
    {
        $p = $this->pelanggan();

        for ($i = 0; $i < 3; $i++) {
            $this->post('/lupa-password', ['email' => $p->email])->assertSessionHasNoErrors();
        }
        $this->post('/lupa-password', ['email' => $p->email])->assertSessionHasErrors('email');
        $this->assertStringContainsString('Terlalu banyak percobaan', $this->galat());

        // Email lain dari IP yang sama tetap dilayani.
        $this->post('/lupa-password', ['email' => 'sari@ikes.test'])->assertSessionHasNoErrors();
    }

    public function test_pesan_penguncian_lupa_password_sama_untuk_email_tidak_terdaftar(): void
    {
        $p = $this->pelanggan();
        for ($i = 0; $i < 4; $i++) {
            $this->post('/lupa-password', ['email' => $p->email]);
        }
        $pesanTerdaftar = $this->galat();

        for ($i = 0; $i < 4; $i++) {
            $this->post('/lupa-password', ['email' => 'hantu@ikes.test']);
        }

        $this->assertSame($pesanTerdaftar, $this->galat());
    }

    public function test_kirim_ulang_verifikasi_dibatasi_tiga_permintaan(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->post('/verifikasi-email/kirim-ulang', ['email' => 'sari@ikes.test'])->assertSessionHasNoErrors();
        }

        $this->post('/verifikasi-email/kirim-ulang', ['email' => 'sari@ikes.test'])->assertSessionHasErrors('email');
        $this->assertStringContainsString('Terlalu banyak percobaan', $this->galat());
    }

    public function test_reset_password_terkunci_setelah_lima_token_salah_walau_token_benar(): void
    {
        $p = $this->pelanggan();
        $token = Password::broker('pelanggans')->createToken($p);
        $payload = fn (string $t) => [
            'email' => $p->email, 'token' => $t,
            'password' => 'passwordbaru123', 'password_confirmation' => 'passwordbaru123',
        ];

        for ($i = 0; $i < 5; $i++) {
            $this->post('/atur-ulang-password', $payload('token-ngawur'))->assertSessionHasErrors('email');
        }
        $this->post('/atur-ulang-password', $payload($token))->assertSessionHasErrors('email');

        $this->assertStringContainsString('Terlalu banyak percobaan', $this->galat());
        $this->assertTrue(Hash::check('rahasia123', $p->fresh()->password));
    }
}
