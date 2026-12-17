<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordPelangganMail;
use App\Models\Pelanggan;
use App\Services\EmailAkunPelangganService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/** Lupa & reset password akun pelanggan: broker 'pelanggans', respons netral (anti enumerasi), token sekali pakai. */
class PelangganResetPasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false]);
    }

    private function pelanggan(array $o = [], bool $terverifikasi = true): Pelanggan
    {
        $p = Pelanggan::create(array_merge([
            'nama' => 'Rina Wulandari', 'email' => 'rina@ikes.test',
            'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ], $o));

        if ($terverifikasi) {
            $p->forceFill(['email_verified_at' => now()])->save();
        }

        return $p;
    }

    private function galat(): string
    {
        $e = session('errors');
        if (is_object($e)) {
            return (string) $e->first('email');
        }

        $daun = [];
        array_walk_recursive($e, function ($v) use (&$daun) {
            if (is_string($v) && $v !== ':message') {
                $daun[] = $v;
            }
        });

        return (string) ($daun[0] ?? '');
    }

    private function token(Pelanggan $p): string
    {
        return Password::broker('pelanggans')->createToken($p);
    }

    private function reset(Pelanggan|string $email, string $token, array $o = [])
    {
        return $this->post('/atur-ulang-password', array_merge([
            'email' => $email instanceof Pelanggan ? $email->email : $email,
            'token' => $token,
            'password' => 'passwordbaru123', 'password_confirmation' => 'passwordbaru123',
        ], $o));
    }

    public function test_broker_pelanggans_terpisah_dari_broker_admin(): void
    {
        $this->assertSame('pelanggans', config('auth.passwords.pelanggans.provider'));
        $this->assertSame('pelanggan_password_reset_tokens', config('auth.passwords.pelanggans.table'));

        $p = $this->pelanggan();
        $this->token($p);

        $this->assertDatabaseHas('pelanggan_password_reset_tokens', ['email' => $p->email]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $p->email]);
    }

    public function test_halaman_lupa_password_dan_tautan_dari_login(): void
    {
        $this->get('/masuk')->assertOk()->assertSee(route('pelanggan.password.request'), false);
        $this->get('/lupa-password')->assertOk()->assertSee('name="email"', false);
    }

    public function test_permintaan_tautan_untuk_email_terdaftar_mengirim_email_reset(): void
    {
        Mail::fake();
        $p = $this->pelanggan();

        $this->post('/lupa-password', ['email' => $p->email])
            ->assertRedirect(route('pelanggan.password.request'))
            ->assertSessionHas('ok', EmailAkunPelangganService::PESAN_RESET)
            ->assertSessionHasNoErrors();

        Mail::assertSent(ResetPasswordPelangganMail::class, 1);
        Mail::assertSent(ResetPasswordPelangganMail::class, function (ResetPasswordPelangganMail $m) use ($p) {
            $m->assertHasSubject("Atur ulang password akun Ike's Gallery");
            $m->assertSeeInHtml(e($m->tautan), false);

            return $m->hasTo($p->email)
                && str_contains($m->tautan, '/atur-ulang-password/')
                && str_contains($m->tautan, 'email=' . urlencode($p->email));
        });
        $this->assertDatabaseHas('pelanggan_password_reset_tokens', ['email' => $p->email]);
    }

    public function test_respons_lupa_password_sama_untuk_email_terdaftar_dan_tidak_terdaftar(): void
    {
        Mail::fake();
        $p = $this->pelanggan();

        $terdaftar = $this->post('/lupa-password', ['email' => $p->email]);
        $pesanTerdaftar = session('ok');
        $tidak = $this->post('/lupa-password', ['email' => 'hantu@ikes.test']);

        $terdaftar->assertRedirect(route('pelanggan.password.request'));
        $tidak->assertRedirect(route('pelanggan.password.request'))
            ->assertSessionHas('ok', $pesanTerdaftar)
            ->assertSessionHasNoErrors();

        Mail::assertSent(ResetPasswordPelangganMail::class, 1); // hanya untuk akun yang ada
        $this->assertDatabaseMissing('pelanggan_password_reset_tokens', ['email' => 'hantu@ikes.test']);
    }

    public function test_jeda_broker_tidak_membocorkan_keberadaan_akun(): void
    {
        Mail::fake();
        $p = $this->pelanggan();

        // Permintaan kedua dalam 60 detik membuat broker mengembalikan RESET_THROTTLED khusus akun yang ada; layar tetap netral.
        $this->post('/lupa-password', ['email' => $p->email]);
        $this->post('/lupa-password', ['email' => $p->email])
            ->assertRedirect(route('pelanggan.password.request'))
            ->assertSessionHas('ok', EmailAkunPelangganService::PESAN_RESET)
            ->assertSessionHasNoErrors();

        Mail::assertSent(ResetPasswordPelangganMail::class, 1);
    }

    public function test_email_pada_lupa_password_dinormalkan_huruf_kecil(): void
    {
        Mail::fake();
        $p = $this->pelanggan();

        $this->post('/lupa-password', ['email' => '  RINA@Ikes.Test ']);

        Mail::assertSent(ResetPasswordPelangganMail::class, fn (ResetPasswordPelangganMail $m) => $m->hasTo($p->email));
    }

    public function test_halaman_reset_memuat_token_dan_email_dari_tautan(): void
    {
        $this->get('/atur-ulang-password/abc123token?email=rina@ikes.test')
            ->assertOk()
            ->assertSee('value="abc123token"', false)
            ->assertSee('value="rina@ikes.test"', false);
    }

    public function test_reset_dengan_token_valid_mengganti_password_dan_token_sekali_pakai(): void
    {
        $p = $this->pelanggan();
        $token = $this->token($p);

        $this->reset($p, $token)
            ->assertRedirect(route('pelanggan.login'))
            ->assertSessionHas('ok')
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('passwordbaru123', $p->fresh()->password));
        $this->assertFalse(Hash::check('rahasia123', $p->fresh()->password));
        $this->assertDatabaseMissing('pelanggan_password_reset_tokens', ['email' => $p->email]);

        // Token yang sama tidak bisa dipakai lagi.
        $this->reset($p, $token, ['password' => 'lainlagi12345', 'password_confirmation' => 'lainlagi12345'])
            ->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('passwordbaru123', $p->fresh()->password));

        // Password baru berfungsi untuk login.
        $this->post('/masuk', ['email' => $p->email, 'password' => 'passwordbaru123'])->assertRedirect(route('akun'));
        $this->assertAuthenticated('pelanggan');
    }

    public function test_reset_lewat_tautan_email_yang_dikirim(): void
    {
        Mail::fake();
        $p = $this->pelanggan();
        $this->post('/lupa-password', ['email' => $p->email]);

        $tautan = null;
        Mail::assertSent(ResetPasswordPelangganMail::class, function (ResetPasswordPelangganMail $m) use (&$tautan) {
            $tautan = $m->tautan;

            return true;
        });
        parse_str((string) parse_url($tautan, PHP_URL_QUERY), $query);
        $token = basename((string) parse_url($tautan, PHP_URL_PATH));

        $this->get($tautan)->assertOk()->assertSee('value="' . $token . '"', false);
        $this->reset($query['email'], $token)->assertRedirect(route('pelanggan.login'));

        $this->assertTrue(Hash::check('passwordbaru123', $p->fresh()->password));
    }

    public function test_reset_mengganti_remember_token(): void
    {
        $p = $this->pelanggan();
        $p->forceFill(['remember_token' => 'token-lama'])->save();

        $this->reset($p, $this->token($p));

        $this->assertNotSame('token-lama', $p->fresh()->remember_token);
    }

    public function test_reset_memverifikasi_email_yang_belum_terverifikasi(): void
    {
        $p = $this->pelanggan([], terverifikasi: false);
        $this->assertNull($p->fresh()->email_verified_at);

        $this->reset($p, $this->token($p))->assertRedirect(route('pelanggan.login'));

        $this->assertNotNull($p->fresh()->email_verified_at);
    }

    public function test_reset_dengan_token_salah_ditolak_dan_password_tidak_berubah(): void
    {
        $p = $this->pelanggan();
        $this->token($p);

        $this->reset($p, 'token-ngawur')->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('rahasia123', $p->fresh()->password));
        $this->assertDatabaseHas('pelanggan_password_reset_tokens', ['email' => $p->email]); // token asli tetap berlaku
    }

    public function test_token_kedaluwarsa_ditolak(): void
    {
        $p = $this->pelanggan();
        $token = $this->token($p);
        DB::table('pelanggan_password_reset_tokens')->where('email', $p->email)->update(['created_at' => now()->subMinutes(61)]);

        $this->reset($p, $token)->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('rahasia123', $p->fresh()->password));
    }

    public function test_galat_reset_sama_untuk_token_salah_dan_email_tidak_dikenal(): void
    {
        $p = $this->pelanggan();
        $this->token($p);

        $this->reset($p, 'token-ngawur');
        $galatTokenSalah = $this->galat();
        $this->reset('hantu@ikes.test', 'token-ngawur');
        $galatEmailAsing = $this->galat();

        $this->assertNotSame('', $galatTokenSalah);
        $this->assertSame($galatTokenSalah, $galatEmailAsing);
    }

    public function test_token_pelanggan_tidak_berlaku_untuk_email_lain(): void
    {
        $a = $this->pelanggan();
        $b = $this->pelanggan(['email' => 'sari@ikes.test']);
        $tokenA = $this->token($a);

        $this->reset($b, $tokenA)->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('rahasia123', $b->fresh()->password));
    }

    public function test_validasi_password_baru(): void
    {
        $p = $this->pelanggan();
        $token = $this->token($p);

        $this->reset($p, $token, ['password' => 'pendek', 'password_confirmation' => 'pendek'])->assertSessionHasErrors('password');
        $this->reset($p, $token, ['password_confirmation' => 'tidak-sama-12345'])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('rahasia123', $p->fresh()->password));
    }
}
