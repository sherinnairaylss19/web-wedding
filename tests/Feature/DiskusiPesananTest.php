<?php

namespace Tests\Feature;

use App\Models\{Admin, DiskusiPesanan, Klien, Layanan, Pelanggan, Pemesanan};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Tahap 5D: kotak diskusi / catatan per pesanan antara pelanggan pemilik pesanan dan admin.
 *
 * Yang diuji: pelanggan pemilik mengirim dan melihat riwayat, admin membalas dan balasannya terlihat pelanggan,
 * urutan kronologis, penolakan akses (tamu, pelanggan lain, pesanan tanpa akun, pesanan terhapus, pelanggan di rute admin),
 * validasi isi (kosong, terlalu pendek/panjang, bukan teks, batas 2 dan 1000 karakter), perlindungan mass assignment
 * (pemesanan_id, peran, id pengirim selalu dari server), serta escape XSS dan old() pada tampilan kedua sisi.
 */
class DiskusiPesananTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;
    private ?Admin $admin = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null]);   // notifikasi opsional: test tidak pernah memanggil API sungguhan
    }

    /* ---------- Pembantu ---------- */

    private function pelanggan(): Pelanggan
    {
        $this->akun++;

        return Pelanggan::create([
            'nama' => 'Rina ' . $this->akun, 'email' => "rina{$this->akun}@ikes.test",
            'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ]);
    }

    private function admin(): Admin
    {
        return $this->admin ??= Admin::create(['nama' => 'Admin Uji', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']);
    }

    private function sebagaiAdmin()
    {
        return $this->actingAs($this->admin(), 'web');
    }

    private function sebagaiPelanggan(Pelanggan $pel)
    {
        return $this->actingAs($pel, 'pelanggan');
    }

    private function layanan(): Layanan
    {
        return Layanan::create(['nama' => 'Layanan Wedding', 'kategori' => 'Wedding', 'deskripsi' => 'Paket uji', 'harga' => 35_000_000]);
    }

    /** Pesanan lewat model. $denganLayanan = false menghasilkan pesanan tanpa rincian (dipakai untuk uji hapus permanen). */
    private function pesanan(?Pelanggan $pel = null, bool $denganLayanan = true, array $o = []): Pemesanan
    {
        $this->urut++;
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        $p = Pemesanan::create(array_merge([
            'kode' => sprintf('IKG-2026-%03d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel?->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji',
            'total_biaya' => 10_000_000, 'status_pemesanan' => 'Menunggu Konfirmasi',
        ], $o));

        if ($denganLayanan) {
            $l = $this->layanan();
            $p->detail()->create(['layanan_id' => $l->id, 'jumlah' => 1, 'harga_satuan' => $l->harga, 'subtotal' => $l->harga]);
        }

        return $p;
    }

    /** Menulis pesan langsung ke database dengan waktu tertentu (untuk uji tampilan dan urutan). */
    private function tulis(Pemesanan $p, string $peran, string $isi, ?Pelanggan $pel = null, ?Carbon $waktu = null): DiskusiPesanan
    {
        $d = new DiskusiPesanan(['isi' => $isi]);
        $d->pemesanan_id = $p->id;
        $d->pengirim_peran = $peran;
        $d->pelanggan_id = $peran === DiskusiPesanan::PERAN_PELANGGAN ? $pel?->id : null;
        $d->admin_id = $peran === DiskusiPesanan::PERAN_ADMIN ? $this->admin()->id : null;
        if ($waktu) {
            $d->created_at = $waktu;
            $d->updated_at = $waktu;
        }
        $d->save();

        return $d;
    }

    private function urlStatus(Pemesanan $p): string
    {
        return route('pemesanan.status', $p);
    }

    private function urlShow(Pemesanan $p): string
    {
        return route('admin.pemesanan.show', $p);
    }

    private function jumlah(Pemesanan $p): int
    {
        return DiskusiPesanan::where('pemesanan_id', $p->id)->count();
    }

    /* =====================================================================
     *  RUTE
     * ===================================================================== */

    public function test_rute_diskusi_berada_di_balik_middleware_yang_tepat(): void
    {
        $pelanggan = Route::getRoutes()->getByName('pemesanan.diskusi.store');
        $admin = Route::getRoutes()->getByName('admin.pemesanan.diskusi.store');

        $this->assertNotNull($pelanggan);
        $this->assertNotNull($admin);
        $this->assertContains('pelanggan', $pelanggan->gatherMiddleware());
        $this->assertContains('auth', $admin->gatherMiddleware());
    }

    /* =====================================================================
     *  PELANGGAN pemilik pesanan
     * ===================================================================== */

    public function test_pelanggan_pemilik_dapat_mengirim_pesan_dan_melihatnya_di_halaman_status(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->sebagaiPelanggan($pel)->post(route('pemesanan.diskusi.store', $p), ['isi_diskusi' => '  Mohon info jam gladi resik.  '])
            ->assertRedirect($this->urlStatus($p) . '#diskusi-pesanan')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok');

        $this->assertDatabaseHas('diskusi_pesanan', [
            'pemesanan_id' => $p->id, 'pengirim_peran' => 'pelanggan', 'pelanggan_id' => $pel->id,
            'admin_id' => null, 'isi' => 'Mohon info jam gladi resik.',   // spasi tepi dibuang
        ]);

        $this->sebagaiPelanggan($pel)->get($this->urlStatus($p))->assertOk()
            ->assertSee('Diskusi Pesanan')
            ->assertSee('id="diskusi-pesanan"', false)
            ->assertSee('Mohon info jam gladi resik.')
            ->assertSee('Anda')
            ->assertSee('WIB');
    }

    public function test_halaman_status_menampilkan_form_dan_riwayat_kosong_untuk_pesanan_tanpa_diskusi(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->sebagaiPelanggan($pel)->get($this->urlStatus($p))->assertOk()
            ->assertSee('Belum ada pesan')
            ->assertSee('name="isi_diskusi"', false)
            ->assertSee(route('pemesanan.diskusi.store', $p), false);
    }

    public function test_riwayat_tampil_kronologis_dari_yang_terlama(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        // Dibuat dengan urutan id berbeda dari urutan waktu: pesan "Ketiga" disimpan lebih dulu tetapi paling baru.
        $this->tulis($p, 'pelanggan', 'Pesan Ketiga', $pel, Carbon::parse('2026-11-30 12:00:00'));
        $this->tulis($p, 'pelanggan', 'Pesan Pertama', $pel, Carbon::parse('2026-11-30 08:00:00'));
        $this->tulis($p, 'admin', 'Pesan Kedua', null, Carbon::parse('2026-11-30 09:00:00'));
        // Dua pesan pada detik yang sama: urutan mengikuti id.
        $this->tulis($p, 'admin', 'Kembar Satu', null, Carbon::parse('2026-11-30 13:00:00'));
        $this->tulis($p, 'admin', 'Kembar Dua', null, Carbon::parse('2026-11-30 13:00:00'));

        $urutan = ['Pesan Pertama', 'Pesan Kedua', 'Pesan Ketiga', 'Kembar Satu', 'Kembar Dua'];
        $this->assertSame($urutan, $p->diskusi()->pluck('isi')->all());
        $this->sebagaiPelanggan($pel)->get($this->urlStatus($p))->assertOk()->assertSeeInOrder($urutan);
        $this->sebagaiAdmin()->get($this->urlShow($p))->assertOk()->assertSeeInOrder($urutan);
    }

    public function test_pelanggan_hanya_melihat_diskusi_pesanannya_sendiri(): void
    {
        $a = $this->pelanggan();
        $b = $this->pelanggan();
        $pa = $this->pesanan($a);
        $pb = $this->pesanan($b);
        $this->tulis($pa, 'pelanggan', 'RAHASIA-PESANAN-A', $a);
        $this->tulis($pb, 'pelanggan', 'RAHASIA-PESANAN-B', $b);

        $this->sebagaiPelanggan($a)->get($this->urlStatus($pa))->assertOk()
            ->assertSee('RAHASIA-PESANAN-A')->assertDontSee('RAHASIA-PESANAN-B');
    }

    /* =====================================================================
     *  ADMIN
     * ===================================================================== */

    public function test_admin_dapat_membalas_dan_balasan_terlihat_oleh_pelanggan_pemilik(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->tulis($p, 'pelanggan', 'Apakah dekorasi bisa dipasang pagi hari?', $pel);

        $this->sebagaiAdmin()->post(route('admin.pemesanan.diskusi.store', $p), ['isi_diskusi' => 'Bisa, tim kami tiba pukul 07.00.'])
            ->assertRedirect($this->urlShow($p) . '#diskusi-pesanan')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok');

        $this->assertDatabaseHas('diskusi_pesanan', [
            'pemesanan_id' => $p->id, 'pengirim_peran' => 'admin', 'admin_id' => $this->admin()->id,
            'pelanggan_id' => null, 'isi' => 'Bisa, tim kami tiba pukul 07.00.',
        ]);

        // Admin melihat percakapan lengkap beserta namanya sendiri.
        $this->sebagaiAdmin()->get($this->urlShow($p))->assertOk()
            ->assertSee('Diskusi Pesanan')
            ->assertSee('id="diskusi-pesanan"', false)
            ->assertSee('Apakah dekorasi bisa dipasang pagi hari?')
            ->assertSee('Bisa, tim kami tiba pukul 07.00.')
            ->assertSee('Admin Uji')
            ->assertSee(route('admin.pemesanan.diskusi.store', $p), false);

        // Pelanggan pemilik melihat balasan itu sebagai pesan dari tim, tanpa nama akun admin.
        $this->sebagaiPelanggan($pel)->get($this->urlStatus($p))->assertOk()
            ->assertSee('Bisa, tim kami tiba pukul 07.00.')
            ->assertSee("Tim Ike's Gallery")
            ->assertDontSee('Admin Uji');
    }

    public function test_admin_dapat_menulis_di_pesanan_tanpa_akun_pelanggan(): void
    {
        $p = $this->pesanan(null);   // pesanan lama tanpa akun

        $this->sebagaiAdmin()->post(route('admin.pemesanan.diskusi.store', $p), ['isi_diskusi' => 'Catatan untuk pesanan lama.'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $this->jumlah($p));
    }

    /* =====================================================================
     *  AKSES DITOLAK
     * ===================================================================== */

    public function test_tamu_ditolak_dan_tidak_ada_pesan_tersimpan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->tulis($p, 'pelanggan', 'Pesan lama', $pel);

        $this->post(route('pemesanan.diskusi.store', $p), ['isi_diskusi' => 'Dari tamu'])->assertRedirect(route('pelanggan.login'));
        $this->get($this->urlStatus($p))->assertRedirect(route('pelanggan.login'));
        $this->post(route('admin.pemesanan.diskusi.store', $p), ['isi_diskusi' => 'Dari tamu'])->assertRedirect(route('admin.login'));
        $this->get($this->urlShow($p))->assertRedirect(route('admin.login'));

        $this->assertSame(1, $this->jumlah($p));
    }

    public function test_pelanggan_lain_ditolak_membaca_maupun_mengirim(): void
    {
        $pemilik = $this->pelanggan();
        $lain = $this->pelanggan();
        $p = $this->pesanan($pemilik);
        $this->tulis($p, 'pelanggan', 'PESAN-PRIBADI-PEMILIK', $pemilik);

        $this->sebagaiPelanggan($lain)->post(route('pemesanan.diskusi.store', $p), ['isi_diskusi' => 'Saya menyusup'])->assertForbidden();
        $this->sebagaiPelanggan($lain)->get($this->urlStatus($p))->assertForbidden()->assertDontSee('PESAN-PRIBADI-PEMILIK');
        // Data tidak valid pun tetap 403 (otorisasi lebih dulu dari validasi): tidak membocorkan apa pun lewat galat.
        $this->sebagaiPelanggan($lain)->post(route('pemesanan.diskusi.store', $p), ['isi_diskusi' => ''])->assertForbidden();

        $this->assertSame(1, $this->jumlah($p));
    }

    public function test_pesanan_tanpa_akun_dan_kode_tidak_ada_mendapat_403_yang_sama(): void
    {
        $pel = $this->pelanggan();
        $tanpaAkun = $this->pesanan(null);

        $this->sebagaiPelanggan($pel)->post(route('pemesanan.diskusi.store', $tanpaAkun), ['isi_diskusi' => 'Halo'])->assertForbidden();
        $this->sebagaiPelanggan($pel)->post('/cek-pesanan/IKG-1999-999/diskusi', ['isi_diskusi' => 'Halo'])->assertForbidden();

        $this->assertSame(0, $this->jumlah($tanpaAkun));
    }

    public function test_pelanggan_ditolak_di_rute_admin_walau_pemilik_pesanan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        // Di produksi guard bawaan tetap 'web' (admin); actingAs(..., 'pelanggan') mengubahnya, jadi kembalikan.
        $this->actingAs($pel, 'pelanggan');
        auth()->shouldUse('web');
        $this->assertTrue(auth('pelanggan')->check());
        $this->assertFalse(auth('web')->check());

        $this->post(route('admin.pemesanan.diskusi.store', $p), ['isi_diskusi' => 'Menyamar admin'])->assertRedirect(route('admin.login'));
        $this->get($this->urlShow($p))->assertRedirect(route('admin.login'));

        $this->assertSame(0, $this->jumlah($p));
    }

    public function test_admin_tanpa_login_pelanggan_ditolak_di_rute_pelanggan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->sebagaiAdmin()->post(route('pemesanan.diskusi.store', $p), ['isi_diskusi' => 'Lewat rute pelanggan'])
            ->assertRedirect(route('pelanggan.login'));

        $this->assertSame(0, $this->jumlah($p));
    }

    public function test_pesanan_terhapus_lunak_tidak_bisa_menerima_pesan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $url = fn (string $nama) => route($nama, $p);
        $urlPelanggan = $url('pemesanan.diskusi.store');
        $urlAdmin = $url('admin.pemesanan.diskusi.store');

        $p->delete();   // soft delete

        $this->sebagaiPelanggan($pel)->post($urlPelanggan, ['isi_diskusi' => 'Halo'])->assertForbidden();
        $this->sebagaiAdmin()->post($urlAdmin, ['isi_diskusi' => 'Halo'])->assertNotFound();

        $this->assertSame(0, DiskusiPesanan::count());
    }

    public function test_pesanan_admin_yang_tidak_ada_menghasilkan_404(): void
    {
        $this->sebagaiAdmin()->post('/admin/pemesanan/IKG-1999-999/diskusi', ['isi_diskusi' => 'Halo'])->assertNotFound();
    }

    /* =====================================================================
     *  VALIDASI
     * ===================================================================== */

    public function test_pelanggan_menolak_isi_tidak_valid_tanpa_menyimpan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $url = route('pemesanan.diskusi.store', $p);

        $kasus = [
            'kosong' => [['isi_diskusi' => ''], 'Isi pesan wajib diisi.'],
            'hilang' => [[], 'Isi pesan wajib diisi.'],
            'hanya spasi' => [['isi_diskusi' => "   \n  "], 'Isi pesan wajib diisi.'],
            'satu karakter' => [['isi_diskusi' => 'a'], 'Isi pesan minimal 2 karakter.'],
            'satu karakter dengan spasi' => [['isi_diskusi' => '   a   '], 'Isi pesan minimal 2 karakter.'],
            'terlalu panjang' => [['isi_diskusi' => str_repeat('a', 1001)], 'Isi pesan maksimal 1000 karakter.'],
            'bukan teks' => [['isi_diskusi' => ['x']], 'Isi pesan harus berupa teks.'],
        ];

        foreach ($kasus as $nama => [$data, $pesan]) {
            $this->sebagaiPelanggan($pel)->post($url, $data)
                ->assertRedirect($this->urlStatus($p) . '#diskusi-pesanan')
                ->assertSessionHasErrors(['isi_diskusi' => $pesan]);
        }

        $this->assertSame(0, $this->jumlah($p), 'Isi tidak valid tidak boleh tersimpan');
    }

    public function test_admin_menolak_isi_tidak_valid_tanpa_menyimpan(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $url = route('admin.pemesanan.diskusi.store', $p);

        $kasus = [
            'kosong' => [['isi_diskusi' => ''], 'Isi balasan wajib diisi.'],
            'hilang' => [[], 'Isi balasan wajib diisi.'],
            'hanya spasi' => [['isi_diskusi' => '    '], 'Isi balasan wajib diisi.'],
            'satu karakter' => [['isi_diskusi' => 'a'], 'Isi balasan minimal 2 karakter.'],
            'terlalu panjang' => [['isi_diskusi' => str_repeat('a', 1001)], 'Isi balasan maksimal 1000 karakter.'],
            'bukan teks' => [['isi_diskusi' => ['x']], 'Isi balasan harus berupa teks.'],
        ];

        foreach ($kasus as $nama => [$data, $pesan]) {
            $this->sebagaiAdmin()->post($url, $data)
                ->assertRedirect($this->urlShow($p) . '#diskusi-pesanan')
                ->assertSessionHasErrors(['isi_diskusi' => $pesan]);
        }

        $this->assertSame(0, $this->jumlah($p));
    }

    public function test_batas_panjang_2_dan_1000_karakter_diterima_termasuk_huruf_multibyte(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $url = route('pemesanan.diskusi.store', $p);

        $this->sebagaiPelanggan($pel)->post($url, ['isi_diskusi' => 'Ok'])->assertSessionHasNoErrors();
        $this->sebagaiPelanggan($pel)->post($url, ['isi_diskusi' => str_repeat('a', 1000)])->assertSessionHasNoErrors();
        $this->sebagaiPelanggan($pel)->post($url, ['isi_diskusi' => str_repeat('é', 1000)])->assertSessionHasNoErrors();   // dihitung per karakter, bukan per byte
        $this->sebagaiAdmin()->post(route('admin.pemesanan.diskusi.store', $p), ['isi_diskusi' => str_repeat('b', 1000)])->assertSessionHasNoErrors();

        $this->assertSame(4, $this->jumlah($p));
    }

    /* =====================================================================
     *  KEAMANAN: mass assignment dan XSS
     * ===================================================================== */

    public function test_pelanggan_tidak_bisa_memanipulasi_pemesanan_id_peran_atau_pengirim_lewat_request_body(): void
    {
        $pel = $this->pelanggan();
        $lainPel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lain = $this->pesanan($lainPel);

        $this->sebagaiPelanggan($pel)->post(route('pemesanan.diskusi.store', $p), [
            'isi_diskusi' => 'Pesan sah', 'pemesanan_id' => $lain->id, 'pengirim_peran' => 'admin',
            'pelanggan_id' => $lainPel->id, 'admin_id' => $this->admin()->id, 'id' => 9999, 'created_at' => '2000-01-01 00:00:00',
        ])->assertSessionHasNoErrors();

        $d = DiskusiPesanan::firstOrFail();
        $this->assertEquals($p->id, $d->pemesanan_id);
        $this->assertSame('pelanggan', $d->pengirim_peran);
        $this->assertEquals($pel->id, $d->pelanggan_id);
        $this->assertNull($d->admin_id);
        $this->assertNotEquals(9999, $d->id);
        $this->assertTrue($d->created_at->year >= 2026, 'created_at tidak boleh diisi dari request');
        $this->assertSame(0, $this->jumlah($lain), 'Pesanan lain tidak boleh menerima pesan');
    }

    public function test_admin_tidak_bisa_memanipulasi_peran_atau_pengirim_lewat_request_body(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lain = $this->pesanan($this->pelanggan());

        $this->sebagaiAdmin()->post(route('admin.pemesanan.diskusi.store', $p), [
            'isi_diskusi' => 'Balasan sah', 'pemesanan_id' => $lain->id, 'pengirim_peran' => 'pelanggan', 'pelanggan_id' => $pel->id, 'admin_id' => 9999,
        ])->assertSessionHasNoErrors();

        $d = DiskusiPesanan::firstOrFail();
        $this->assertEquals($p->id, $d->pemesanan_id);
        $this->assertSame('admin', $d->pengirim_peran);
        $this->assertNull($d->pelanggan_id);
        $this->assertEquals($this->admin()->id, $d->admin_id);
        $this->assertSame(0, $this->jumlah($lain));
    }

    public function test_isi_pesan_selalu_ter_escape_di_halaman_pelanggan_dan_admin(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $xss = '<script>alert("xss")</script> <b>tebal</b>';

        $this->sebagaiPelanggan($pel)->post(route('pemesanan.diskusi.store', $p), ['isi_diskusi' => $xss])->assertSessionHasNoErrors();
        $this->sebagaiAdmin()->post(route('admin.pemesanan.diskusi.store', $p), ['isi_diskusi' => '<img src=x onerror=alert(1)>'])->assertSessionHasNoErrors();

        // Tersimpan apa adanya (data mentah), tetapi tidak pernah dicetak sebagai HTML.
        $this->assertSame($xss, $p->diskusi()->firstOrFail()->isi);

        foreach ([$this->sebagaiPelanggan($pel)->get($this->urlStatus($p)), $this->sebagaiAdmin()->get($this->urlShow($p))] as $res) {
            $res->assertOk()
                ->assertSee(e($xss), false)
                ->assertDontSee('<script>alert("xss")</script>', false)
                ->assertDontSee('<b>tebal</b>', false)
                ->assertSee(e('<img src=x onerror=alert(1)>'), false)
                ->assertDontSee('<img src=x onerror=alert(1)>', false);
        }
    }

    /* =====================================================================
     *  OLD() dan galat pada tampilan
     * ===================================================================== */

    public function test_form_pelanggan_menampilkan_galat_dan_mempertahankan_isian_ter_escape(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $res = $this->sebagaiPelanggan($pel)->followingRedirects()
            ->post(route('pemesanan.diskusi.store', $p), ['isi_diskusi' => '<i>kursif-uji</i>' . str_repeat('a', 1001)])
            ->assertOk();

        $res->assertSee('Isi pesan maksimal 1000 karakter.')
            ->assertSee('&lt;i&gt;kursif-uji&lt;/i&gt;', false)   // isian lama dipertahankan dan ter-escape
            ->assertDontSee('<i>kursif-uji</i>', false);
        $this->assertSame(0, $this->jumlah($p));
    }

    public function test_form_admin_menampilkan_galat_dan_mempertahankan_isian_ter_escape(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $res = $this->sebagaiAdmin()->followingRedirects()
            ->post(route('admin.pemesanan.diskusi.store', $p), ['isi_diskusi' => '<i>kursif-uji</i>' . str_repeat('a', 1001)])
            ->assertOk();

        $res->assertSee('Isi balasan maksimal 1000 karakter.')
            ->assertSee('&lt;i&gt;kursif-uji&lt;/i&gt;', false)
            ->assertDontSee('<i>kursif-uji</i>', false);
        $this->assertSame(0, $this->jumlah($p));
    }

    /* =====================================================================
     *  DATA
     * ===================================================================== */

    public function test_diskusi_ikut_terhapus_saat_pesanan_dihapus_permanen_tetapi_tidak_saat_dihapus_lunak(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, false);   // tanpa rincian agar tidak terhalang relasi lain saat hapus permanen
        $this->tulis($p, 'pelanggan', 'Pesan satu', $pel);
        $this->tulis($p, 'admin', 'Pesan dua');

        $p->delete();   // hapus lunak: percakapan tetap ada
        $this->assertSame(2, DiskusiPesanan::where('pemesanan_id', $p->id)->count());

        $p->forceDelete();   // hapus permanen: ikut terhapus (cascade)
        $this->assertDatabaseMissing('diskusi_pesanan', ['pemesanan_id' => $p->id]);
    }

    public function test_pesan_tetap_tersimpan_bila_akun_pengirim_dihapus(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, false);
        $d = $this->tulis($p, 'pelanggan', 'Pesan dari akun yang kelak dihapus', $pel);

        // Dilepas dari pesanan lebih dulu: pesanan.pelanggan_id mungkin dibatasi relasi, yang diuji di sini hanya diskusi_pesanan.pelanggan_id.
        $p->forceFill(['pelanggan_id' => null])->save();
        $pel->delete();

        $d->refresh();
        $this->assertNull($d->pelanggan_id);
        $this->assertSame('Pesan dari akun yang kelak dihapus', $d->isi);
    }
}
