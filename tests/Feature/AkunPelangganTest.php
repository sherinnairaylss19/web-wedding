<?php

namespace Tests\Feature;

use App\Models\{Klien, Layanan, Pelanggan, Pemesanan};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
- Alur pelanggan: klik "Pesan" -> login/daftar -> kembali ke form pemesanan -> halaman Akun Saya.
- Pemesanan dan akun wajib login guard 'pelanggan'; Cek Pesanan dan katalog tetap publik.
 */
class AkunPelangganTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false]);
    }

    private function layanan(): Layanan
    {
        return Layanan::create(['nama' => 'Wedding Lengkap', 'kategori' => 'Wedding', 'deskripsi' => 'Paket uji', 'harga' => 35_000_000]);
    }

    private function pelanggan(array $o = []): Pelanggan
    {
        $this->akun++;

        return Pelanggan::create(array_merge([
            'nama' => 'Rina Wulandari', 'email' => "rina{$this->akun}@ikes.test",
            'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ], $o));
    }

    private function tujuan(Layanan $l): string
    {
        return url('/pemesanan') . '?layanan=' . $l->id;
    }

    /** Kirim pemesanan sebagai $pel; nomor WA klien selalu berbeda. */
    private function pesan(Pelanggan $pel, Layanan $l, array $o = [])
    {
        $this->urut++;

        return $this->actingAs($pel, 'pelanggan')->post('/pemesanan', array_merge([
            'nama' => 'Pemesan Uji', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT),
            'items' => [['layanan_id' => $l->id, 'jumlah' => 1]],
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(),
            'lokasi_acara' => 'Gedung Uji',
        ], $o));
    }

    /** Pesanan langsung lewat model (tanpa HTTP), agar permintaan berikutnya bisa dilakukan sebagai tamu. */
    private function pesananModel(Pelanggan $pel, string $kode = 'IKG-2026-901'): Pemesanan
    {
        $k = Klien::create(['nama' => 'Klien Uji', 'no_hp' => '0813-0000-1111']);

        return Pemesanan::create([
            'kode' => $kode, 'klien_id' => $k->id, 'pelanggan_id' => $pel->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji', 'total_biaya' => 1000,
        ]);
    }

    /* ---------- Wajib login + tujuan disimpan ---------- */

    public function test_tamu_membuka_form_pemesanan_diarahkan_ke_login_dan_tujuan_disimpan(): void
    {
        $l = $this->layanan();

        $this->get('/pemesanan?layanan=' . $l->id)
            ->assertRedirect(route('pelanggan.login'))
            ->assertSessionHas('info')
            ->assertSessionHas('pelanggan.intended', $this->tujuan($l));
    }

    public function test_tamu_mengirim_form_pemesanan_ditolak_dan_tidak_tersimpan(): void
    {
        $l = $this->layanan();

        $this->post('/pemesanan', [
            'nama' => 'Tamu', 'no_hp' => '0812-3456-7890', 'items' => [['layanan_id' => $l->id, 'jumlah' => 1]],
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji',
        ])->assertRedirect(route('pelanggan.login'))
          ->assertSessionHas('pelanggan.intended', route('pemesanan.create'));

        $this->assertDatabaseCount('pemesanan', 0);
    }

    public function test_tombol_pesan_di_katalog_mengarah_ke_form_dengan_layanan(): void
    {
        $l = $this->layanan();

        // Katalog tetap publik dan tombol Pesan membawa ?layanan=ID (yang kemudian dicegat login).
        $this->get('/katalog')->assertOk()->assertSee(route('pemesanan.create', ['layanan' => $l->id]), false);
        $this->get(route('pemesanan.create', ['layanan' => $l->id]))->assertRedirect(route('pelanggan.login'));
    }

    public function test_alur_pesan_login_kembali_ke_form_dengan_layanan_terpilih(): void
    {
        $l = $this->layanan();
        $pel = $this->pelanggan();

        $this->get('/pemesanan?layanan=' . $l->id)->assertRedirect(route('pelanggan.login'));
        $this->get('/masuk')->assertOk()->assertSee('Silakan login atau daftar terlebih dahulu untuk memesan.');

        $this->post('/masuk', ['email' => $pel->email, 'password' => 'rahasia123'])->assertRedirect($this->tujuan($l));

        // Form terbuka dengan layanan yang dipilih tadi (option terpilih) dan data akun sudah terisi.
        $res = $this->get($this->tujuan($l))->assertOk()->assertSee('Rina Wulandari')->assertSee('0812-3456-7890');
        $this->assertMatchesRegularExpression('/<option value="' . $l->id . '"[^>]*\sselected\b/', $res->getContent());
    }

    public function test_alur_daftar_lalu_login_kembali_ke_form_pemesanan(): void
    {
        $l = $this->layanan();
        $this->get('/pemesanan?layanan=' . $l->id);

        // Pendaftar tidak otomatis login (anti enumerasi email): ia diarahkan ke halaman verifikasi, tujuan awal tetap tersimpan.
        $this->post('/daftar', [
            'nama' => 'Sari Dewi', 'email' => 'sari@ikes.test', 'no_hp' => '0813-1111-2222',
            'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('pelanggan.verifikasi.notice'));

        $this->assertGuest('pelanggan');
        $this->assertDatabaseHas('pelanggans', ['email' => 'sari@ikes.test', 'no_hp' => '0813-1111-2222']);

        // (Wajib verifikasi dimatikan di phpunit.xml; alur dengan verifikasi diuji di PelangganVerifikasiEmailTest.)
        $this->post('/masuk', ['email' => 'sari@ikes.test', 'password' => 'rahasia123'])->assertRedirect($this->tujuan($l));
        $this->get($this->tujuan($l))->assertOk()->assertSee('Sari Dewi');
    }

    public function test_login_gagal_tidak_menghilangkan_tujuan(): void
    {
        $l = $this->layanan();
        $pel = $this->pelanggan();
        $this->get('/pemesanan?layanan=' . $l->id);

        $this->post('/masuk', ['email' => $pel->email, 'password' => 'salah-salah'])->assertSessionHasErrors('email');
        $this->post('/masuk', ['email' => $pel->email, 'password' => 'rahasia123'])->assertRedirect($this->tujuan($l));
    }

    public function test_tujuan_di_luar_domain_diabaikan(): void
    {
        $pel = $this->pelanggan();

        $this->withSession(['pelanggan.intended' => 'https://evil.example/curi'])
            ->post('/masuk', ['email' => $pel->email, 'password' => 'rahasia123'])
            ->assertRedirect(route('akun'));
    }

    public function test_form_daftar_menampilkan_dan_mewajibkan_nomor_whatsapp(): void
    {
        $this->get('/daftar')->assertOk()->assertSee('name="no_hp"', false);

        $dasar = ['nama' => 'Sari Dewi', 'email' => 'sari@ikes.test', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'];
        $this->post('/daftar', $dasar)->assertSessionHasErrors('no_hp');
        $this->post('/daftar', $dasar + ['no_hp' => '123'])->assertSessionHasErrors('no_hp');
        $this->assertDatabaseCount('pelanggans', 0);
    }

    /* ---------- Halaman Akun Saya ---------- */

    public function test_akun_butuh_login(): void
    {
        $this->get('/akun')
            ->assertRedirect(route('pelanggan.login'))
            ->assertSessionHas('pelanggan.intended', route('akun'));
    }

    public function test_login_tanpa_tujuan_menuju_akun_yang_menampilkan_profil(): void
    {
        $pel = $this->pelanggan(['nama' => 'Dewi Lestari', 'email' => 'dewi@ikes.test', 'no_hp' => '0812-3456-7890']);

        $this->post('/masuk', ['email' => 'dewi@ikes.test', 'password' => 'rahasia123'])->assertRedirect(route('akun'));

        $this->get('/akun')->assertOk()
            ->assertSee('Dewi Lestari')->assertSee('dewi@ikes.test')
            ->assertSee('+62 812-3456-7890')          // nomor WhatsApp dinormalkan dan dirapikan
            ->assertSee('Belum ada pemesanan');
    }

    public function test_masuk_saat_sudah_login_diarahkan_ke_akun(): void
    {
        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/masuk')->assertRedirect(route('akun'));
    }

    public function test_akun_hanya_menampilkan_pesanan_milik_sendiri_beserta_rincian(): void
    {
        $l = $this->layanan();
        $a = $this->pelanggan();
        $b = $this->pelanggan();

        $this->pesan($a, $l, [
            'items' => [['layanan_id' => $l->id, 'jumlah' => 1, 'custom_request' => 'Dekor warna emas']],
            'lokasi_acara' => 'Gedung Anggrek', 'lokasi_detail' => 'Dekat alun-alun',
        ]);
        $this->pesan($b, $l, ['lokasi_acara' => 'Gedung Melati']);
        $pa = Pemesanan::where('pelanggan_id', $a->id)->firstOrFail();
        $pb = Pemesanan::where('pelanggan_id', $b->id)->firstOrFail();

        $this->actingAs($a, 'pelanggan')->get('/akun')->assertOk()
            ->assertSee('Pemesanan Aktif')
            ->assertSee($pa->kode)->assertSee('Menunggu Konfirmasi')
            ->assertSee('Gedung Anggrek')->assertSee('Dekat alun-alun')
            ->assertSee('Wedding Lengkap')->assertSee('Dekor warna emas')
            ->assertSee(tgl_long($pa->tanggal_acara))
            ->assertDontSee($pb->kode)->assertDontSee('Gedung Melati');
    }

    public function test_pesanan_aktif_menutup_pemesanan_baru_dan_selesai_membukanya_lagi(): void
    {
        $l = $this->layanan();
        $pel = $this->pelanggan();
        $this->pesan($pel, $l);

        $this->actingAs($pel, 'pelanggan')->get('/akun')->assertOk()
            ->assertSee('Pemesanan baru belum dapat dibuat')
            ->assertSee('Satu akun hanya dapat memiliki')
            ->assertDontSee('Buat Pemesanan Baru');
        $this->get('/pemesanan')->assertOk()->assertSee('masih memiliki pemesanan aktif');

        Pemesanan::firstOrFail()->update(['status_pemesanan' => 'Selesai']);

        $this->get('/akun')->assertOk()
            ->assertSee('Riwayat Pesanan')
            ->assertSee('Buat Pemesanan Baru')
            ->assertDontSee('Pemesanan baru belum dapat dibuat');
    }

    public function test_akun_menaut_ke_cek_pesanan_dan_testimoni(): void
    {
        $l = $this->layanan();
        $pel = $this->pelanggan();
        $this->pesan($pel, $l);
        $p = Pemesanan::firstOrFail();

        $this->get('/akun')->assertOk()
            ->assertSee(route('pemesanan.cek'), false)
            ->assertSee(route('testimoni.kirim'), false)
            // Pesanan ini masih aktif (belum Selesai), jadi belum layak: tidak ada tombol "Beri Testimoni" untuknya
            // (tombol per pesanan diuji di TestimoniPesananLayakTest).
            ->assertDontSee(route('testimoni', ['kode' => $p->kode]), false)
            ->assertDontSee('Beri Testimoni')
            ->assertSee(route('pemesanan.status', $p), false)   // tautan langsung ke status (otorisasi lewat login + kepemilikan)
            ->assertDontSee('signature=', false);
    }

    public function test_menu_header_menampilkan_akun_saya_hanya_untuk_pelanggan_login(): void
    {
        $tamuHtml = $this->get('/katalog')->assertOk()->getContent();
        preg_match('/<header\b[^>]*>.*?<\/header>/is', $tamuHtml, $headerMatch);
        $headerTamu = $headerMatch[0] ?? $tamuHtml;
        $this->assertStringNotContainsString(route('akun'), $headerTamu);

        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/katalog')->assertOk()->assertSee(route('akun'), false);
    }

    /* ---------- Ringkasan hanya untuk pemilik ---------- */

    public function test_ringkasan_tanpa_tanda_tangan_ditolak_bahkan_untuk_tamu(): void
    {
        $p = $this->pesananModel($this->pelanggan());

        $this->get('/pemesanan/' . $p->kode)->assertForbidden();
    }

    public function test_ringkasan_tamu_diarahkan_login_dan_hanya_pemilik_yang_boleh_melihat(): void
    {
        $a = $this->pelanggan();
        $b = $this->pelanggan();
        $p = $this->pesananModel($a);
        $url = URL::signedRoute('pemesanan.ringkasan', ['pemesanan' => $p->kode]);

        // Tamu: ke login, tujuan (tautan bertanda tangan) disimpan.
        $this->get($url)->assertRedirect(route('pelanggan.login'))->assertSessionHas('pelanggan.intended');

        // Akun lain: ditolak. Pemilik: boleh.
        $this->actingAs($b, 'pelanggan')->get($url)->assertForbidden();
        $this->actingAs($a, 'pelanggan')->get($url)->assertOk()->assertSee($p->kode);
    }

    /* ---------- Halaman publik; Cek Pesanan kini area pelanggan (lihat CekPesananTest) ---------- */

    public function test_halaman_publik_tetap_bisa_dibuka_tamu_tetapi_cek_pesanan_tidak(): void
    {
        $this->get('/cek-pesanan')->assertRedirect(route('pelanggan.login'));
        $this->get('/katalog')->assertOk();
        $this->get('/gallery')->assertOk();
        $this->get('/profil')->assertOk();
    }
}