<?php

namespace Tests\Feature;

use App\Models\{Admin, Klien, Pelanggan, Pemesanan, Testimoni};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tampilan testimoni (Tahap 4B-2):
 *  - publik: beranda dan /testimoni hanya menampilkan testimoni berstatus Tampil;
 *  - pelanggan: status dan arti testimoni yang sudah dikirim (Testimoni Saya, Akun Saya, Status Pesanan);
 *  - admin: daftar moderasi, filter, tombol aksi per status, dan efeknya ke halaman publik;
 *  - keamanan: semua teks dari pengguna (isi, nama klien, nama akun) di-escape.
 */
class TestimoniTampilanTest extends TestCase
{
    use RefreshDatabase;

    private const XSS_ISI = '<script>alert("isi")</script>';
    private const XSS_NAMA = '<img src=x onerror=alert(1)>';

    private int $akun = 0;
    private int $urut = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false]);
    }

    private function pelanggan(array $o = []): Pelanggan
    {
        $this->akun++;

        return Pelanggan::create(array_merge([
            'nama' => 'Rina ' . $this->akun, 'email' => "rina{$this->akun}@ikes.test",
            'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ], $o));
    }

    private function admin(): Admin
    {
        return Admin::create(['nama' => 'Admin Uji', 'email' => 'moderasi@x.test', 'password' => 'rahasia123']);
    }

    /** $pel null = pesanan lama tanpa akun. */
    private function pesanan(?Pelanggan $pel = null, string $status = 'Selesai', string $nama = 'Ayu Pratiwi'): Pemesanan
    {
        $this->urut++;
        $k = Klien::create(['nama' => $nama, 'no_hp' => '0812-7000-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        return Pemesanan::create([
            'kode' => sprintf('IKG-2026-%03d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel?->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji',
            'total_biaya' => 35_000_000, 'status_pemesanan' => $status,
        ]);
    }

    private function testimoni(Pemesanan $p, string $status = Testimoni::STATUS_TAMPIL, array $o = []): Testimoni
    {
        return $p->testimoni()->create(array_merge([
            'pelanggan_id' => $p->pelanggan_id, 'rating' => 5, 'isi' => 'Pelayanannya sangat memuaskan dan rapi.',
            'status_tampil' => $status,
        ], $o));
    }

    /** Penjelasan status untuk pelanggan, tanpa menyimpan apa pun. */
    private function ket(string $status): string
    {
        return (new Testimoni(['status_tampil' => $status]))->keteranganPelanggan();
    }

    /* ================= Publik ================= */

    public function test_beranda_hanya_menampilkan_tiga_testimoni_tampil_terbaru(): void
    {
        foreach (['Ulasan paling lama sekali.', 'Ulasan kedua terlama.', 'Ulasan ketiga terbaru.', 'Ulasan keempat terbaru.', 'Ulasan kelima terbaru.'] as $i => $isi) {
            $this->testimoni($this->pesanan(), Testimoni::STATUS_TAMPIL, ['isi' => $isi, 'created_at' => now()->subDays(10 - $i)]);
        }
        $this->testimoni($this->pesanan(), Testimoni::STATUS_MENUNGGU, ['isi' => 'Ulasan belum disetujui.', 'created_at' => now()]);
        $this->testimoni($this->pesanan(), Testimoni::STATUS_DISEMBUNYIKAN, ['isi' => 'Ulasan sudah disembunyikan.', 'created_at' => now()]);

        $this->get('/')->assertOk()
            ->assertSee('Ulasan ketiga terbaru.')->assertSee('Ulasan keempat terbaru.')->assertSee('Ulasan kelima terbaru.')
            ->assertDontSee('Ulasan paling lama sekali.')->assertDontSee('Ulasan kedua terlama.')
            ->assertDontSee('Ulasan belum disetujui.')->assertDontSee('Ulasan sudah disembunyikan.');
    }

    public function test_beranda_tanpa_testimoni_tampil_tidak_memuat_bagian_testimoni(): void
    {
        $this->testimoni($this->pesanan(), Testimoni::STATUS_MENUNGGU, ['isi' => 'Masih menunggu persetujuan.']);

        $this->get('/')->assertOk()
            ->assertDontSee('TESTIMONIALS &amp; REVIEWS', false)
            ->assertDontSee('Masih menunggu persetujuan.');
    }

    public function test_halaman_testimoni_hanya_menghitung_dan_menampilkan_yang_tampil(): void
    {
        $this->testimoni($this->pesanan(), Testimoni::STATUS_TAMPIL, ['rating' => 5, 'isi' => 'Tampil bintang lima.']);
        $this->testimoni($this->pesanan(), Testimoni::STATUS_TAMPIL, ['rating' => 4, 'isi' => 'Tampil bintang empat.']);
        $this->testimoni($this->pesanan(), Testimoni::STATUS_MENUNGGU, ['rating' => 1, 'isi' => 'Menunggu bintang satu.']);
        $this->testimoni($this->pesanan(), Testimoni::STATUS_DISEMBUNYIKAN, ['rating' => 1, 'isi' => 'Disembunyikan bintang satu.']);

        $this->get('/testimoni')->assertOk()
            ->assertSee('2 ulasan')->assertSee('4.5')
            ->assertSee('Tampil bintang lima.')->assertSee('Tampil bintang empat.')
            ->assertSee('Rating 5 dari 5', false)
            ->assertDontSee('Menunggu bintang satu.')->assertDontSee('Disembunyikan bintang satu.');
    }

    public function test_halaman_testimoni_kosong_menampilkan_pesan_dan_ringkasan_nol(): void
    {
        $this->get('/testimoni')->assertOk()->assertSee('Belum ada testimoni.')->assertSee('0 ulasan');
    }

    public function test_foto_testimoni_tampil_di_halaman_publik(): void
    {
        $this->testimoni($this->pesanan(), Testimoni::STATUS_TAMPIL, ['foto' => 'testimoni/uji.jpg']);

        foreach (['/', '/testimoni'] as $url) {
            $this->get($url)->assertOk()->assertSee('storage/testimoni/uji.jpg', false);
        }
    }

    public function test_testimoni_publik_di_escape(): void
    {
        $this->testimoni($this->pesanan(null, 'Selesai', self::XSS_NAMA), Testimoni::STATUS_TAMPIL, ['isi' => self::XSS_ISI, 'foto' => 'testimoni/xss.jpg']);

        foreach (['/', '/testimoni'] as $url) {
            $this->get($url)->assertOk()
                ->assertDontSee(self::XSS_ISI, false)
                ->assertDontSee('<img src=x', false)
                ->assertSee(e(self::XSS_ISI), false)
                ->assertSee(e(self::XSS_NAMA), false)
                ->assertSee('alt="Foto dari ' . e(self::XSS_NAMA) . '"', false);   // atribut juga di-escape
        }
    }

    public function test_testimoni_pesanan_terhapus_lunak_tetap_tampil_di_publik(): void
    {
        $p = $this->pesanan(null, 'Selesai', 'Klien Terhapus');
        $this->testimoni($p, Testimoni::STATUS_TAMPIL, ['isi' => 'Ulasan dari pesanan yang dihapus lunak.']);
        $p->delete();

        foreach (['/', '/testimoni'] as $url) {
            $this->get($url)->assertOk()->assertSee('Ulasan dari pesanan yang dihapus lunak.')->assertSee('Klien Terhapus');
        }
    }

    public function test_nama_klien_dan_inisial_aman_untuk_data_tidak_lengkap(): void
    {
        $t = $this->testimoni($this->pesanan(null, 'Selesai', 'budi santoso wijaya'));
        $this->assertSame('budi santoso wijaya', $t->namaKlien());
        $this->assertSame('BS', $t->inisial());

        $tanpaRelasi = new Testimoni();   // tanpa pesanan / klien
        $this->assertSame(Testimoni::NAMA_CADANGAN, $tanpaRelasi->namaKlien());
        $this->assertSame('KI', $tanpaRelasi->inisial());
    }

    /* ================= Pelanggan: status testimoni ================= */

    public function test_testimoni_saya_menampilkan_setiap_status_beserta_artinya(): void
    {
        $a = $this->pelanggan();
        $this->testimoni($this->pesanan($a), Testimoni::STATUS_MENUNGGU, ['isi' => 'Isi milik saya menunggu.']);
        $this->testimoni($this->pesanan($a), Testimoni::STATUS_TAMPIL, ['isi' => 'Isi milik saya tampil.']);
        $this->testimoni($this->pesanan($a), Testimoni::STATUS_DISEMBUNYIKAN, ['isi' => 'Isi milik saya disembunyikan.']);
        $this->testimoni($this->pesanan($this->pelanggan()), Testimoni::STATUS_MENUNGGU, ['isi' => 'Isi milik akun lain.']);

        $this->actingAs($a, 'pelanggan')->get('/testimoni')->assertOk()
            ->assertSee('Testimoni Saya')
            ->assertSee('Isi milik saya menunggu.')->assertSee('Isi milik saya tampil.')->assertSee('Isi milik saya disembunyikan.')
            ->assertSee($this->ket(Testimoni::STATUS_MENUNGGU))
            ->assertSee($this->ket(Testimoni::STATUS_TAMPIL))
            ->assertSee($this->ket(Testimoni::STATUS_DISEMBUNYIKAN))
            ->assertDontSee('Isi milik akun lain.');
    }

    public function test_testimoni_saya_tidak_muncul_untuk_tamu_atau_akun_tanpa_testimoni(): void
    {
        $this->testimoni($this->pesanan($this->pelanggan()), Testimoni::STATUS_TAMPIL, ['isi' => 'Ulasan akun lain yang tampil.']);

        $this->get('/testimoni')->assertOk()->assertDontSee('Testimoni Saya')->assertSee('Ulasan akun lain yang tampil.');
        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/testimoni')->assertOk()->assertDontSee('Testimoni Saya');
    }

    public function test_testimoni_saya_di_escape_dan_isi_panjang_dipotong(): void
    {
        $a = $this->pelanggan();
        $this->testimoni($this->pesanan($a), Testimoni::STATUS_MENUNGGU, ['isi' => '<b>tebal</b> ' . str_repeat('x', 300)]);

        $this->actingAs($a, 'pelanggan')->get('/testimoni')->assertOk()
            ->assertDontSee('<b>tebal</b>', false)
            ->assertSee('&lt;b&gt;tebal&lt;/b&gt;', false)
            ->assertSee(str_repeat('x', 100))
            ->assertDontSee(str_repeat('x', 200));
    }

    public function test_akun_saya_menampilkan_arti_status_testimoni_tanpa_tombol_beri_testimoni(): void
    {
        foreach ([Testimoni::STATUS_MENUNGGU, Testimoni::STATUS_TAMPIL, Testimoni::STATUS_DISEMBUNYIKAN] as $status) {
            $a = $this->pelanggan();
            $this->testimoni($this->pesanan($a), $status);

            $res = $this->actingAs($a, 'pelanggan')->get('/akun')->assertOk()
                ->assertSee('Testimoni:')
                ->assertSee($this->ket($status))
                ->assertDontSee('Beri Testimoni');

            foreach (array_diff(Testimoni::STATUS_SEMUA, [$status]) as $lain) {
                $res->assertDontSee($this->ket($lain));
            }
        }
    }

    public function test_status_pesanan_menampilkan_kartu_testimoni_anda(): void
    {
        $a = $this->pelanggan();
        $p = $this->pesanan($a);
        $this->testimoni($p, Testimoni::STATUS_MENUNGGU, ['rating' => 4, 'isi' => 'Isi kartu status pesanan.', 'foto' => 'testimoni/status.jpg']);

        $this->actingAs($a, 'pelanggan')->get('/cek-pesanan/' . $p->kode)->assertOk()
            ->assertSee('Testimoni Anda')
            ->assertSee('Isi kartu status pesanan.')
            ->assertSee('Rating 4 dari 5', false)
            ->assertSee($this->ket(Testimoni::STATUS_MENUNGGU))
            ->assertSee('storage/testimoni/status.jpg', false)
            ->assertDontSee('Beri Testimoni');
    }

    public function test_status_pesanan_tanpa_testimoni_tidak_menampilkan_kartu(): void
    {
        $a = $this->pelanggan();
        $p = $this->pesanan($a, 'Dikonfirmasi');

        $this->actingAs($a, 'pelanggan')->get('/cek-pesanan/' . $p->kode)->assertOk()->assertDontSee('Testimoni Anda');
    }

    public function test_status_pesanan_mengescape_isi_testimoni(): void
    {
        $a = $this->pelanggan();
        $p = $this->pesanan($a);
        $this->testimoni($p, Testimoni::STATUS_TAMPIL, ['isi' => self::XSS_ISI]);

        $this->actingAs($a, 'pelanggan')->get('/cek-pesanan/' . $p->kode)->assertOk()
            ->assertDontSee(self::XSS_ISI, false)
            ->assertSee(e(self::XSS_ISI), false);
    }

    /* ================= Admin: moderasi ================= */

    public function test_moderasi_butuh_login_admin(): void
    {
        $t = $this->testimoni($this->pesanan(), Testimoni::STATUS_MENUNGGU);

        $this->get('/admin/testimoni')->assertRedirect('/admin/login');
        $this->patch(route('admin.testimoni.update', $t), ['status_tampil' => 'Tampil'])->assertRedirect('/admin/login');

        $this->assertSame(Testimoni::STATUS_MENUNGGU, $t->fresh()->status_tampil);
    }

    public function test_pelanggan_login_tidak_bisa_memoderasi(): void
    {
        $a = $this->pelanggan();
        $t = $this->testimoni($this->pesanan($a), Testimoni::STATUS_MENUNGGU);

        // Login pelanggan yang sesungguhnya (bukan actingAs, yang mengubah guard bawaan menjadi 'pelanggan' dan bisa meloloskan middleware auth).
        $this->post('/masuk', ['email' => $a->email, 'password' => 'rahasia123'])->assertRedirect();
        $this->assertAuthenticated('pelanggan');

        $this->patch(route('admin.testimoni.update', $t), ['status_tampil' => 'Tampil'])->assertRedirect('/admin/login');
        $this->get('/admin/testimoni')->assertRedirect('/admin/login');

        $this->assertSame(Testimoni::STATUS_MENUNGGU, $t->fresh()->status_tampil);
    }

    public function test_admin_melihat_semua_testimoni_dengan_jumlah_per_status(): void
    {
        $this->testimoni($this->pesanan(), Testimoni::STATUS_MENUNGGU, ['isi' => 'Isi admin menunggu.']);
        $this->testimoni($this->pesanan(), Testimoni::STATUS_TAMPIL, ['isi' => 'Isi admin tampil.']);
        $this->testimoni($this->pesanan(), Testimoni::STATUS_DISEMBUNYIKAN, ['isi' => 'Isi admin disembunyikan.']);

        $this->actingAs($this->admin())->get('/admin/testimoni')->assertOk()
            ->assertSee('Semua (3)')->assertSee('Menunggu (1)')->assertSee('Tampil (1)')->assertSee('Disembunyikan (1)')
            ->assertSee('testimoni menunggu peninjauan Anda.')
            ->assertSee('Isi admin menunggu.')->assertSee('Isi admin tampil.')->assertSee('Isi admin disembunyikan.');
    }

    public function test_filter_status_hanya_menampilkan_status_itu_dan_nilai_tidak_sah_jadi_semua(): void
    {
        $this->testimoni($this->pesanan(), Testimoni::STATUS_MENUNGGU, ['isi' => 'Isi filter menunggu.']);
        $this->testimoni($this->pesanan(), Testimoni::STATUS_TAMPIL, ['isi' => 'Isi filter tampil.']);
        $this->testimoni($this->pesanan(), Testimoni::STATUS_DISEMBUNYIKAN, ['isi' => 'Isi filter disembunyikan.']);
        $this->actingAs($this->admin());

        $this->get('/admin/testimoni?status=Menunggu')->assertOk()
            ->assertSee('Isi filter menunggu.')->assertDontSee('Isi filter tampil.')->assertDontSee('Isi filter disembunyikan.');

        foreach (['/admin/testimoni?status=Bebas', '/admin/testimoni?status[]=Tampil'] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('Isi filter menunggu.')->assertSee('Isi filter tampil.')->assertSee('Isi filter disembunyikan.');
        }
    }

    public function test_filter_tanpa_hasil_menampilkan_keadaan_kosong(): void
    {
        $this->actingAs($this->admin());

        $this->get('/admin/testimoni')->assertOk()->assertSee('Belum ada testimoni yang masuk.')->assertDontSee('menunggu peninjauan Anda.');

        $this->testimoni($this->pesanan(), Testimoni::STATUS_TAMPIL);
        $this->get('/admin/testimoni?status=Menunggu')->assertOk()->assertSee('Tidak ada testimoni pada status ini.');
    }

    public function test_tombol_aksi_sesuai_status(): void
    {
        $this->testimoni($this->pesanan(), Testimoni::STATUS_MENUNGGU);
        $this->testimoni($this->pesanan(), Testimoni::STATUS_TAMPIL);
        $this->testimoni($this->pesanan(), Testimoni::STATUS_DISEMBUNYIKAN);
        $this->actingAs($this->admin());

        $this->get('/admin/testimoni?status=Menunggu')->assertOk()
            ->assertSee('Setujui')->assertSee('Sembunyikan')->assertDontSee('Tampilkan');
        $this->get('/admin/testimoni?status=Tampil')->assertOk()
            ->assertSee('Sembunyikan')->assertDontSee('Setujui')->assertDontSee('Tampilkan');
        $this->get('/admin/testimoni?status=Disembunyikan')->assertOk()
            ->assertSee('Tampilkan')->assertDontSee('Setujui')->assertDontSee('Sembunyikan');
    }

    public function test_admin_melihat_metadata_foto_dan_akun_pengirim(): void
    {
        $pel = $this->pelanggan(['nama' => 'Rina Pengirim']);
        $p = $this->pesanan($pel);
        $this->testimoni($p, Testimoni::STATUS_MENUNGGU, ['foto' => 'testimoni/admin.jpg']);
        $lama = $this->pesanan(null);
        $this->testimoni($lama, Testimoni::STATUS_TAMPIL);

        $this->actingAs($this->admin())->get('/admin/testimoni')->assertOk()
            ->assertSee($p->kode)->assertSee($lama->kode)
            ->assertSee('Acara ' . tgl_long($p->tanggal_acara))
            ->assertSee('Dikirim ')
            ->assertSee('Akun: Rina Pengirim')
            ->assertSee('Testimoni lama (tanpa akun)')
            ->assertSee('storage/testimoni/admin.jpg', false);
    }

    public function test_daftar_admin_diurutkan_dari_yang_terbaru(): void
    {
        $this->testimoni($this->pesanan(), Testimoni::STATUS_TAMPIL, ['isi' => 'Isi urutan lama.', 'created_at' => now()->subDays(5)]);
        $this->testimoni($this->pesanan(), Testimoni::STATUS_TAMPIL, ['isi' => 'Isi urutan baru.', 'created_at' => now()->subDay()]);

        $this->actingAs($this->admin())->get('/admin/testimoni')->assertOk()->assertSeeInOrder(['Isi urutan baru.', 'Isi urutan lama.']);
    }

    public function test_admin_tetap_melihat_testimoni_pesanan_terhapus_lunak(): void
    {
        $p = $this->pesanan(null, 'Selesai', 'Klien Terhapus Admin');
        $this->testimoni($p, Testimoni::STATUS_MENUNGGU, ['isi' => 'Isi pesanan terhapus di admin.']);
        $p->delete();

        $this->actingAs($this->admin())->get('/admin/testimoni')->assertOk()
            ->assertSee('Klien Terhapus Admin')->assertSee($p->kode)->assertSee('Isi pesanan terhapus di admin.');
    }

    public function test_moderasi_admin_mengescape_isi_nama_klien_dan_nama_akun(): void
    {
        $pel = $this->pelanggan(['nama' => '<i>Rina</i>']);
        $this->testimoni($this->pesanan($pel, 'Selesai', self::XSS_NAMA), Testimoni::STATUS_MENUNGGU, ['isi' => self::XSS_ISI]);

        $this->actingAs($this->admin())->get('/admin/testimoni')->assertOk()
            ->assertDontSee(self::XSS_ISI, false)
            ->assertDontSee('<img src=x', false)
            ->assertDontSee('<i>Rina</i>', false)
            ->assertSee(e(self::XSS_ISI), false)
            ->assertSee(e(self::XSS_NAMA), false)
            ->assertSee('Akun: ' . e('<i>Rina</i>'), false);
    }

    /* ================= Admin: aksi moderasi dan efeknya ================= */

    public function test_menyetujui_testimoni_menampilkannya_di_halaman_publik(): void
    {
        $t = $this->testimoni($this->pesanan(), Testimoni::STATUS_MENUNGGU, ['isi' => 'Isi yang akan disetujui admin.']);
        $this->get('/')->assertDontSee('Isi yang akan disetujui admin.');
        $this->get('/testimoni')->assertDontSee('Isi yang akan disetujui admin.');

        $this->actingAs($this->admin())->from('/admin/testimoni')
            ->patch(route('admin.testimoni.update', $t), ['status_tampil' => 'Tampil'])
            ->assertRedirect('/admin/testimoni')
            ->assertSessionHas('ok', 'Status testimoni diperbarui. Testimoni kini tampil di beranda dan halaman Testimoni.');

        $this->assertSame(Testimoni::STATUS_TAMPIL, $t->fresh()->status_tampil);
        $this->get('/')->assertSee('Isi yang akan disetujui admin.');
        $this->get('/testimoni')->assertSee('Isi yang akan disetujui admin.');
    }

    public function test_menyembunyikan_testimoni_menghapusnya_dari_publik_dan_pelanggan_melihat_statusnya(): void
    {
        $a = $this->pelanggan();
        $t = $this->testimoni($this->pesanan($a), Testimoni::STATUS_TAMPIL, ['isi' => 'Isi yang akan disembunyikan admin.']);
        $this->get('/testimoni')->assertSee('Isi yang akan disembunyikan admin.');

        $this->actingAs($this->admin())->from('/admin/testimoni')
            ->patch(route('admin.testimoni.update', $t), ['status_tampil' => 'Disembunyikan'])
            ->assertRedirect('/admin/testimoni')
            ->assertSessionHas('ok', 'Status testimoni diperbarui. Testimoni tidak lagi tampil di halaman publik.');

        $this->assertSame(Testimoni::STATUS_DISEMBUNYIKAN, $t->fresh()->status_tampil);
        $this->get('/')->assertDontSee('Isi yang akan disembunyikan admin.');
        $this->get('/testimoni')->assertDontSee('Isi yang akan disembunyikan admin.');

        // Pemiliknya tetap melihat testimoninya sendiri, dengan status dan artinya.
        $this->actingAs($a, 'pelanggan')->get('/testimoni')->assertOk()
            ->assertSee('Testimoni Saya')->assertSee('Isi yang akan disembunyikan admin.')
            ->assertSee($this->ket(Testimoni::STATUS_DISEMBUNYIKAN));
    }

    public function test_status_tidak_sah_ditolak_dan_data_tidak_berubah(): void
    {
        $t = $this->testimoni($this->pesanan(), Testimoni::STATUS_MENUNGGU);
        $this->actingAs($this->admin());

        foreach ([['status_tampil' => 'Bebas'], ['status_tampil' => ['Tampil']], []] as $data) {
            $this->from('/admin/testimoni')->patch(route('admin.testimoni.update', $t), $data)->assertSessionHasErrors('status_tampil');
        }

        $this->assertSame(Testimoni::STATUS_MENUNGGU, $t->fresh()->status_tampil);
    }
}
