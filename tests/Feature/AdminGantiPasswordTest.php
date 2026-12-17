<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Temuan T-1: layar ganti password admin (password lama wajib, aturan password baru, hashing, penguncian tebak password lama). */
class AdminGantiPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const LAMA = 'PasswordLama-12345';
    private const BARU = 'PasswordBaru-67890';

    protected function setUp(): void
    {
        parent::setUp();
        // Pembatas IP kasar di routes/web.php dimatikan agar yang diuji murni pembatas email + IP di controller.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function admin(): Admin
    {
        return Admin::create(['nama' => 'Ike', 'email' => 'ike@ikes.test', 'password' => self::LAMA]);
    }

    private function ganti(array $o = [])
    {
        return $this->put(route('admin.password.update'), array_merge([
            'current_password' => self::LAMA,
            'password' => self::BARU,
            'password_confirmation' => self::BARU,
        ], $o));
    }

    public function test_tamu_diarahkan_ke_login(): void
    {
        $this->get(route('admin.password.edit'))->assertRedirect(route('admin.login'));
        $this->put(route('admin.password.update'), ['current_password' => 'x', 'password' => 'y'])->assertRedirect(route('admin.login'));
    }

    public function test_halaman_terbuka_untuk_admin_dan_ada_di_menu(): void
    {
        $this->actingAs($this->admin())->get(route('admin.password.edit'))
            ->assertOk()->assertSee('Ubah Password Admin')->assertSee('Ganti Password');
    }

    public function test_berhasil_mengganti_password_dengan_hash_baru_dan_memutar_remember_token(): void
    {
        $admin = $this->admin();
        $admin->forceFill(['remember_token' => 'token-lama'])->save();

        $this->actingAs($admin)->ganti()
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.password.edit'))->assertSessionHas('ok');

        $segar = $admin->fresh();
        $this->assertTrue(Hash::check(self::BARU, $segar->password));
        $this->assertFalse(Hash::check(self::LAMA, $segar->password));
        $this->assertNotSame(self::BARU, $segar->password);
        $this->assertStringStartsWith('$2y$', $segar->password);
        $this->assertNotSame('token-lama', $segar->remember_token);
    }

    public function test_setelah_ganti_hanya_password_baru_yang_bisa_masuk(): void
    {
        $this->actingAs($this->admin())->ganti()->assertSessionHasNoErrors();
        $this->post(route('admin.logout'));

        $this->post(route('admin.login.attempt'), ['email' => 'ike@ikes.test', 'password' => self::LAMA])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post(route('admin.login.attempt'), ['email' => 'ike@ikes.test', 'password' => self::BARU])->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticated();
    }

    public function test_password_lama_salah_ditolak_dan_password_tidak_berubah(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->ganti(['current_password' => 'SalahSalah-12345'])->assertSessionHasErrors(['current_password' => 'Password lama salah.']);

        $this->assertTrue(Hash::check(self::LAMA, $admin->fresh()->password));
    }

    public function test_password_lama_wajib_diisi(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->ganti(['current_password' => ''])->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check(self::LAMA, $admin->fresh()->password));
    }

    public function test_konfirmasi_harus_sama(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->ganti(['password_confirmation' => 'BedaSekali-12345'])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check(self::LAMA, $admin->fresh()->password));
    }

    public function test_password_baru_tidak_boleh_sama_dengan_yang_lama(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->ganti(['password' => self::LAMA, 'password_confirmation' => self::LAMA])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check(self::LAMA, $admin->fresh()->password));
    }

    public function test_aturan_kekuatan_password_baru(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        foreach (['Pendek1Ab' => 'minimal', 'passwordbaru12345' => 'huruf besar', 'PASSWORDBARU12345' => 'huruf kecil', 'PasswordBaruSaja' => 'angka'] as $buruk => $kata) {
            $this->ganti(['password' => $buruk, 'password_confirmation' => $buruk])->assertSessionHasErrors('password');
            $this->assertTrue(Hash::check(self::LAMA, $admin->fresh()->password), "Password '{$buruk}' ({$kata}) seharusnya ditolak.");
        }
    }

    public function test_tebakan_password_lama_dikunci_setelah_lima_gagal_walau_berikutnya_benar(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        for ($i = 0; $i < 5; $i++) {
            $this->ganti(['current_password' => 'SalahSalah-12345'])->assertSessionHasErrors(['current_password' => 'Password lama salah.']);
        }

        // Jendela penguncian 900 detik: pesannya "15 menit" selama satu menit pertama (tes berjalan jauh lebih singkat).
        $this->ganti()->assertSessionHasErrors(['current_password' => 'Terlalu banyak percobaan. Silakan coba lagi dalam 15 menit.']);
        $this->assertTrue(Hash::check(self::LAMA, $admin->fresh()->password));
    }
}
