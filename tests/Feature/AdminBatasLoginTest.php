<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * Temuan T-1: pembatas login admin per KOMBINASI email + IP (App\Services\BatasPercobaanAdmin).
 * Batas bawaan (config ikes.admin.batas.login): 5 percobaan gagal.
 */
class AdminBatasLoginTest extends TestCase
{
    use RefreshDatabase;

    private const IP_LAIN = '10.20.30.40';
    private const PASSWORD = 'PasswordAdmin-12345';

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.admin.batas.login' => ['maks' => 5, 'detik' => 900]]);
        // Pembatas IP kasar di routes/web.php (throttle:10,1) dimatikan agar yang diuji murni pembatas email + IP di controller.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function admin(string $email = 'ike@ikes.test'): Admin
    {
        return Admin::create(['nama' => 'Ike', 'email' => $email, 'password' => self::PASSWORD]);
    }

    /** Kirim $n login gagal untuk $email. */
    private function gagalLogin(string $email, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->post('/admin/login', ['email' => $email, 'password' => 'salah-salah'])->assertSessionHasErrors('email');
        }
    }

    private function masuk(string $email)
    {
        return $this->post('/admin/login', ['email' => $email, 'password' => self::PASSWORD]);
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

    public function test_pesan_gagal_biasa_tidak_berubah(): void
    {
        $a = $this->admin();

        $this->post('/admin/login', ['email' => $a->email, 'password' => 'salah-salah'])
            ->assertSessionHasErrors(['email' => 'Email atau password salah. Silakan isi ulang.']);
    }

    public function test_empat_gagal_belum_mengunci(): void
    {
        $a = $this->admin();
        $this->gagalLogin($a->email, 4);

        $this->masuk($a->email)->assertRedirect('/admin');

        $this->assertAuthenticated();
    }

    public function test_terkunci_setelah_lima_gagal_walau_password_benar(): void
    {
        $a = $this->admin();
        $this->gagalLogin($a->email, 5);

        $this->masuk($a->email)->assertSessionHasErrors('email');

        $this->assertStringContainsString('Terlalu banyak percobaan', $this->galat());
        $this->assertGuest();
    }

    public function test_kunci_berlaku_per_kombinasi_email_dan_ip(): void
    {
        $a = $this->admin();
        $this->gagalLogin($a->email, 5); // terkunci untuk IP bawaan (127.0.0.1)

        // Email yang sama dari IP lain: tidak terkunci.
        $this->withServerVariables(['REMOTE_ADDR' => self::IP_LAIN])->post('/admin/login', ['email' => $a->email, 'password' => self::PASSWORD])
            ->assertRedirect('/admin');
        $this->assertAuthenticated();
    }

    public function test_email_lain_dari_ip_yang_sama_tidak_ikut_terkunci(): void
    {
        $a = $this->admin();
        $b = $this->admin('sari@ikes.test');
        $this->gagalLogin($a->email, 5);

        $this->masuk($b->email)->assertRedirect('/admin');

        $this->assertAuthenticatedAs($b);
    }

    public function test_penulisan_email_berbeda_huruf_memakai_kunci_yang_sama(): void
    {
        $a = $this->admin();
        $this->gagalLogin($a->email, 5);

        $this->masuk('IKE@Ikes.Test')->assertSessionHasErrors('email');

        $this->assertStringContainsString('Terlalu banyak percobaan', $this->galat());
    }

    public function test_pesan_penguncian_sama_untuk_email_terdaftar_dan_tidak_terdaftar(): void
    {
        $a = $this->admin();

        $this->gagalLogin($a->email, 5);
        $this->post('/admin/login', ['email' => $a->email, 'password' => 'salah-salah']);
        $pesanTerdaftar = $this->galat();

        $this->gagalLogin('hantu@ikes.test', 5);
        $this->post('/admin/login', ['email' => 'hantu@ikes.test', 'password' => 'salah-salah'])->assertSessionHasErrors('email');
        $pesanTidak = $this->galat();

        $this->assertStringContainsString('Terlalu banyak percobaan', $pesanTidak);
        $this->assertSame($pesanTerdaftar, $pesanTidak);
    }

    public function test_login_berhasil_menghapus_hitungan_gagal(): void
    {
        $a = $this->admin();

        $this->gagalLogin($a->email, 3);
        $this->masuk($a->email)->assertRedirect('/admin');
        $this->post(route('admin.logout'));

        // Tanpa penghapusan, 3 + 3 = 6 gagal akan mengunci percobaan benar berikutnya.
        $this->gagalLogin($a->email, 3);
        $this->masuk($a->email)->assertRedirect('/admin');
        $this->assertAuthenticated();
    }

    public function test_kegagalan_validasi_bentuk_tidak_dihitung_sebagai_percobaan(): void
    {
        $a = $this->admin();

        for ($i = 0; $i < 6; $i++) {
            $this->post('/admin/login', ['email' => $a->email, 'password' => ''])->assertSessionHasErrors('password');
        }

        $this->masuk($a->email)->assertRedirect('/admin');
        $this->assertAuthenticated();
    }

    public function test_batas_dapat_diatur_lewat_config(): void
    {
        config(['ikes.admin.batas.login' => ['maks' => 2, 'detik' => 900]]);
        $a = $this->admin();
        $this->gagalLogin($a->email, 2);

        $this->masuk($a->email)->assertSessionHasErrors('email');

        $this->assertStringContainsString('Terlalu banyak percobaan', $this->galat());
    }
}
