<?php

namespace Tests\Feature;

use App\Models\Admin;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Temuan T-1: password awal admin tidak lagi di-hard-code ('admin123'); dari env atau acak, dan tidak menimpa akun yang sudah ada. */
class AdminPasswordAwalSeederTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'owner@ikes.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.admin_email' => self::EMAIL, 'ikes.admin.password_awal' => '', 'ikes.admin.password_min' => 12]);
    }

    private function seedDatabase()
    {
        return $this->artisan('db:seed', ['--class' => DatabaseSeeder::class]);
    }

    public function test_password_dari_env_dipakai_dan_tersimpan_sebagai_hash(): void
    {
        config(['ikes.admin.password_awal' => 'KataSandiUji-2026']);

        $this->seedDatabase()->expectsOutputToContain('Akun admin dibuat')->assertSuccessful();

        $admin = Admin::where('email', self::EMAIL)->firstOrFail();
        $this->assertTrue(Hash::check('KataSandiUji-2026', $admin->password));
        $this->assertFalse(Hash::check('admin123', $admin->password));
        $this->assertNotSame('KataSandiUji-2026', $admin->password);
        $this->assertStringStartsWith('$2y$', $admin->password);
    }

    public function test_tanpa_env_password_acak_dibuat_dan_ditampilkan_sekali(): void
    {
        $this->seedDatabase()->expectsOutputToContain('Password awal admin')->assertSuccessful();

        $admin = Admin::where('email', self::EMAIL)->firstOrFail();
        $this->assertFalse(Hash::check('admin123', $admin->password));
        $this->assertStringStartsWith('$2y$', $admin->password);
    }

    public function test_password_env_terlalu_pendek_atau_admin123_diabaikan(): void
    {
        config(['ikes.admin.password_awal' => 'admin123']);

        $this->seedDatabase()->expectsOutputToContain('diabaikan')->assertSuccessful();

        $admin = Admin::where('email', self::EMAIL)->firstOrFail();
        $this->assertFalse(Hash::check('admin123', $admin->password));
    }

    public function test_akun_yang_sudah_ada_tidak_ditimpa_saat_seeder_diulang(): void
    {
        Admin::create(['nama' => 'Ike', 'email' => self::EMAIL, 'password' => 'SudahAda-12345']);
        config(['ikes.admin.password_awal' => 'KataSandiUji-2026']);

        $this->seedDatabase()->assertSuccessful();
        $this->seedDatabase()->assertSuccessful();

        $this->assertSame(1, Admin::count());
        $this->assertTrue(Hash::check('SudahAda-12345', Admin::firstOrFail()->password));
    }

    public function test_akun_lama_yang_masih_admin123_diperingatkan_tanpa_diubah(): void
    {
        Admin::create(['nama' => 'Ike', 'email' => self::EMAIL, 'password' => 'admin123']);

        $this->seedDatabase()->expectsOutputToContain('admin123')->assertSuccessful();

        $this->assertTrue(Hash::check('admin123', Admin::firstOrFail()->password));
    }
}
