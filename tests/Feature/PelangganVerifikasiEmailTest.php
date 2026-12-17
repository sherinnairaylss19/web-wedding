<?php

namespace Tests\Feature;

use App\Mail\AkunSudahTerdaftarMail;
use App\Mail\VerifikasiEmailPelangganMail;
use App\Models\{Layanan, Pelanggan};
use App\Services\EmailAkunPelangganService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Verifikasi email akun pelanggan dan anti enumerasi email pada pendaftaran / kirim ulang.
 * phpunit.xml mematikan wajib verifikasi agar tes lain tidak terpengaruh; tes di sini menyalakannya per kasus.
 */
class PelangganVerifikasiEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false]);
    }

    private function wajib(bool $nilai = true): void
    {
        config(['ikes.auth.wajib_verifikasi' => $nilai]);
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

    private function dataDaftar(array $o = []): array
    {
        return array_merge([
            'nama' => 'Sari Dewi', 'email' => 'sari@ikes.test', 'no_hp' => '0813-1111-2222',
            'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ], $o);
    }

    private function tautan(Pelanggan $p): string
    {
        return app(EmailAkunPelangganService::class)->tautanVerifikasi($p);
    }

    /* ---------- Pendaftaran ---------- */

    public function test_daftar_membuat_akun_belum_terverifikasi_dan_mengirim_tautan_tanpa_login(): void
    {
        Mail::fake();

        $this->post('/daftar', $this->dataDaftar())
            ->assertRedirect(route('pelanggan.verifikasi.notice'))
            ->assertSessionHas('ok', EmailAkunPelangganService::PESAN_VERIFIKASI)
            ->assertSessionHasNoErrors();

        $this->assertGuest('pelanggan');
        $p = Pelanggan::sole();
        $this->assertSame('sari@ikes.test', $p->email);
        $this->assertNull($p->email_verified_at);
        $this->assertTrue(Hash::check('rahasia123', $p->password));

        Mail::assertSent(VerifikasiEmailPelangganMail::class, 1);
        Mail::assertSent(VerifikasiEmailPelangganMail::class, function (VerifikasiEmailPelangganMail $m) {
            $m->assertHasSubject("Verifikasi email akun Ike's Gallery");
            $m->assertSeeInHtml($m->tautan);

            return $m->hasTo('sari@ikes.test')
                && str_contains($m->tautan, '/verifikasi-email/')
                && str_contains($m->tautan, 'signature=')
                && str_contains($m->tautan, 'expires=');
        });
        Mail::assertNotSent(AkunSudahTerdaftarMail::class);
    }

    public function test_email_pendaftaran_disimpan_huruf_kecil(): void
    {
        Mail::fake();

        $this->post('/daftar', $this->dataDaftar(['email' => '  Sari@Ikes.TEST ']))->assertSessionHasNoErrors();

        $this->assertSame('sari@ikes.test', Pelanggan::sole()->email);
    }

    public function test_halaman_menunggu_verifikasi_menampilkan_form_kirim_ulang(): void
    {
        $this->get('/verifikasi-email')->assertOk()->assertSee(route('pelanggan.verifikasi.resend'), false);
    }

    public function test_daftar_dengan_email_yang_sudah_ada_memberi_respons_identik_tanpa_galat(): void
    {
        Mail::fake();

        // Pendaftaran email baru: respons acuan.
        $this->post('/daftar', $this->dataDaftar(['email' => 'baru@ikes.test']))
            ->assertRedirect(route('pelanggan.verifikasi.notice'));
        $pesanBaru = session('ok');

        // Email yang sudah punya akun (huruf besar pun dikenali): respons harus sama persis, tanpa galat "email sudah dipakai".
        $ada = $this->pelanggan();
        $this->post('/daftar', $this->dataDaftar(['nama' => 'Penyusup', 'email' => 'RINA@ikes.test', 'password' => 'passwordpenyusup', 'password_confirmation' => 'passwordpenyusup']))
            ->assertRedirect(route('pelanggan.verifikasi.notice'))
            ->assertSessionHas('ok', $pesanBaru)
            ->assertSessionHasNoErrors();

        // Akun lama tidak berubah dan tidak ada akun ganda.
        $this->assertDatabaseCount('pelanggans', 2);
        $this->assertSame('Rina Wulandari', $ada->fresh()->nama);
        $this->assertTrue(Hash::check('rahasia123', $ada->fresh()->password));

        // Pemilik email diberi tahu lewat email, bukan lewat layar.
        Mail::assertSent(AkunSudahTerdaftarMail::class, 1);
        Mail::assertSent(AkunSudahTerdaftarMail::class, fn (AkunSudahTerdaftarMail $m) => $m->hasTo('rina@ikes.test'));
        Mail::assertSent(VerifikasiEmailPelangganMail::class, 1); // hanya untuk akun baru tadi
    }

    public function test_kegagalan_kirim_email_tidak_menggagalkan_pendaftaran_dan_tidak_terlihat_pengguna(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('SMTP putus'));

        $this->post('/daftar', $this->dataDaftar())
            ->assertRedirect(route('pelanggan.verifikasi.notice'))
            ->assertSessionHas('ok', EmailAkunPelangganService::PESAN_VERIFIKASI)
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('pelanggans', 1);
        Log::shouldHaveReceived('error')->once();
    }

    /* ---------- Tautan verifikasi ---------- */

    public function test_tautan_verifikasi_valid_menandai_email_terverifikasi(): void
    {
        $p = $this->pelanggan([], terverifikasi: false);

        $this->get($this->tautan($p))
            ->assertRedirect(route('pelanggan.login'))
            ->assertSessionHas('ok');

        $this->assertNotNull($p->fresh()->email_verified_at);
        $this->assertGuest('pelanggan'); // verifikasi tidak otomatis login
    }

    public function test_tautan_verifikasi_boleh_dibuka_dua_kali(): void
    {
        $p = $this->pelanggan([], terverifikasi: false);
        $url = $this->tautan($p);

        $this->get($url)->assertRedirect(route('pelanggan.login'));
        $this->get($url)->assertRedirect(route('pelanggan.login'));
        $this->assertNotNull($p->fresh()->email_verified_at);
    }

    public function test_tautan_tanpa_tanda_tangan_ditolak(): void
    {
        $p = $this->pelanggan([], terverifikasi: false);

        $this->get(route('pelanggan.verifikasi.verify', ['id' => $p->id, 'hash' => sha1($p->email)]))->assertForbidden();

        $this->assertNull($p->fresh()->email_verified_at);
    }

    public function test_tautan_dengan_hash_salah_ditolak_walau_bertanda_tangan(): void
    {
        $p = $this->pelanggan([], terverifikasi: false);
        $url = URL::temporarySignedRoute('pelanggan.verifikasi.verify', now()->addMinutes(60), ['id' => $p->id, 'hash' => sha1('orang-lain@ikes.test')]);

        $this->get($url)->assertForbidden();

        $this->assertNull($p->fresh()->email_verified_at);
    }

    public function test_tautan_kedaluwarsa_ditolak(): void
    {
        $p = $this->pelanggan([], terverifikasi: false);
        $url = URL::temporarySignedRoute('pelanggan.verifikasi.verify', now()->subMinute(), ['id' => $p->id, 'hash' => sha1($p->email)]);

        $this->get($url)->assertForbidden();

        $this->assertNull($p->fresh()->email_verified_at);
    }

    public function test_tautan_lama_tidak_berlaku_setelah_email_diganti(): void
    {
        $p = $this->pelanggan([], terverifikasi: false);
        $url = $this->tautan($p);
        $p->forceFill(['email' => 'baru@ikes.test'])->save();

        $this->get($url)->assertForbidden();

        $this->assertNull($p->fresh()->email_verified_at);
    }

    public function test_tautan_id_akun_lain_dengan_hash_sendiri_ditolak(): void
    {
        $a = $this->pelanggan([], terverifikasi: false);
        $b = $this->pelanggan(['email' => 'sari@ikes.test'], terverifikasi: false);
        $url = URL::temporarySignedRoute('pelanggan.verifikasi.verify', now()->addMinutes(60), ['id' => $b->id, 'hash' => sha1($a->email)]);

        $this->get($url)->assertForbidden();

        $this->assertNull($b->fresh()->email_verified_at);
    }

    /* ---------- Login & area pelanggan saat wajib verifikasi ---------- */

    public function test_login_akun_belum_terverifikasi_ditahan_bila_wajib_verifikasi(): void
    {
        $this->wajib();
        $p = $this->pelanggan([], terverifikasi: false);

        $this->post('/masuk', ['email' => $p->email, 'password' => 'rahasia123'])
            ->assertRedirect(route('pelanggan.verifikasi.notice'))
            ->assertSessionHas('info');

        $this->assertGuest('pelanggan');
    }

    public function test_password_salah_pada_akun_belum_terverifikasi_tidak_membocorkan_status(): void
    {
        $this->wajib();
        $p = $this->pelanggan([], terverifikasi: false);

        $this->post('/masuk', ['email' => $p->email, 'password' => 'salah-salah'])
            ->assertSessionHasErrors(['email' => 'Email atau password salah.']);
        $this->post('/masuk', ['email' => 'hantu@ikes.test', 'password' => 'salah-salah'])
            ->assertSessionHasErrors(['email' => 'Email atau password salah.']);

        $this->assertGuest('pelanggan');
    }

    public function test_login_akun_terverifikasi_berhasil_saat_wajib_verifikasi(): void
    {
        $this->wajib();
        $p = $this->pelanggan();

        $this->post('/masuk', ['email' => $p->email, 'password' => 'rahasia123'])->assertRedirect(route('akun'));

        $this->assertAuthenticatedAs($p, 'pelanggan');
    }

    public function test_sesi_akun_belum_terverifikasi_tidak_bisa_memakai_area_pelanggan_bila_wajib(): void
    {
        $p = $this->pelanggan([], terverifikasi: false);

        $this->wajib(false);
        $this->actingAs($p, 'pelanggan')->get('/akun')->assertOk();

        $this->wajib();
        $this->get('/akun')->assertRedirect(route('pelanggan.verifikasi.notice'));
        $this->getJson('/akun')->assertForbidden();
    }

    public function test_akun_lama_dianggap_terverifikasi_oleh_migrasi(): void
    {
        $sql = file_get_contents(base_path('database/migrations/2026_12_17_000001_add_email_verified_at_to_pelanggans_table.php'));

        $this->assertStringContainsString("whereNull('email_verified_at')->update(['email_verified_at' => now()])", $sql);
    }

    /* ---------- Kirim ulang ---------- */

    public function test_kirim_ulang_untuk_akun_belum_terverifikasi_mengirim_tautan_baru(): void
    {
        Mail::fake();
        $p = $this->pelanggan([], terverifikasi: false);

        $this->post('/verifikasi-email/kirim-ulang', ['email' => $p->email])
            ->assertRedirect(route('pelanggan.verifikasi.notice'))
            ->assertSessionHas('ok', EmailAkunPelangganService::PESAN_VERIFIKASI)
            ->assertSessionHasNoErrors();

        Mail::assertSent(VerifikasiEmailPelangganMail::class, fn (VerifikasiEmailPelangganMail $m) => $m->hasTo($p->email));
    }

    public function test_kirim_ulang_respons_sama_untuk_akun_terverifikasi_dan_email_tak_dikenal(): void
    {
        Mail::fake();
        $belum = $this->pelanggan([], terverifikasi: false);
        $sudah = $this->pelanggan(['email' => 'sari@ikes.test']);

        $this->post('/verifikasi-email/kirim-ulang', ['email' => $belum->email]);
        $acuan = session('ok');

        foreach ([$sudah->email, 'hantu@ikes.test'] as $email) {
            $this->post('/verifikasi-email/kirim-ulang', ['email' => $email])
                ->assertRedirect(route('pelanggan.verifikasi.notice'))
                ->assertSessionHas('ok', $acuan)
                ->assertSessionHasNoErrors();
        }

        Mail::assertSent(VerifikasiEmailPelangganMail::class, 1);                 // hanya untuk akun yang belum terverifikasi
        Mail::assertSent(AkunSudahTerdaftarMail::class, 1);                       // akun terverifikasi diberi tahu lewat email
        Mail::assertSent(AkunSudahTerdaftarMail::class, fn (AkunSudahTerdaftarMail $m) => $m->hasTo($sudah->email));
    }

    /* ---------- Alur lengkap ---------- */

    public function test_alur_lengkap_daftar_verifikasi_login_kembali_ke_tujuan_awal(): void
    {
        Mail::fake();
        $this->wajib();
        $l = Layanan::create(['nama' => 'Wedding Lengkap', 'kategori' => 'Wedding', 'deskripsi' => 'Paket uji', 'harga' => 35_000_000]);
        $tujuan = url('/pemesanan') . '?layanan=' . $l->id;

        $this->get('/pemesanan?layanan=' . $l->id)->assertRedirect(route('pelanggan.login'));
        $this->post('/daftar', $this->dataDaftar())->assertRedirect(route('pelanggan.verifikasi.notice'));

        // Sebelum verifikasi: login ditahan.
        $this->post('/masuk', ['email' => 'sari@ikes.test', 'password' => 'rahasia123'])->assertRedirect(route('pelanggan.verifikasi.notice'));
        $this->assertGuest('pelanggan');

        // Sesudah verifikasi: login membawa pelanggan kembali ke form pemesanan dengan layanan yang tadi dipilih.
        $this->get($this->tautan(Pelanggan::sole()))->assertRedirect(route('pelanggan.login'));
        $this->post('/masuk', ['email' => 'sari@ikes.test', 'password' => 'rahasia123'])->assertRedirect($tujuan);
        $this->assertAuthenticated('pelanggan');
    }
}
