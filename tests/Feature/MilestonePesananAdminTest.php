<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\MilestonePesananController;
use App\Models\{Admin, Klien, Layanan, MilestonePesanan, Pelanggan, Pemesanan};
use App\Services\MilestonePesananService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Tahap 5F-2: admin mengelola checklist kesiapan acara (milestone_pesanan) dari halaman detail pesanan.
 *
 * Yang diuji: akses (tamu dan pelanggan ditolak di semua endpoint), tampilan checklist di halaman detail admin,
 * pembuatan tahapan bawaan untuk pesanan lama (Wedding, Catering, campuran), tambah tahapan (urutan tetap rapi 1..n),
 * tandai selesai/belum (selesai_pada), ubah catatan, hapus tahapan, perlindungan lintas-pesanan (404), pembekuan pada
 * pesanan Dibatalkan, validasi ketat, serta escape dan old() pada tampilan.
 * Tampilan sisi pelanggan (baca-saja) diuji di MilestonePesananTest (tahap 5F-1).
 */
class MilestonePesananAdminTest extends TestCase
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
        return $this->admin ??= Admin::create(['nama' => 'Ike', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']);
    }

    /** Masuk sebagai admin (guard 'web') lalu kembalikan test case agar bisa langsung dirangkai dengan request. */
    private function sebagaiAdmin()
    {
        return $this->actingAs($this->admin(), 'web');
    }

    private function layanan(string $kategori = 'Wedding'): Layanan
    {
        return Layanan::create([
            'nama' => "Layanan {$kategori}", 'kategori' => $kategori, 'deskripsi' => 'Paket uji',
            'harga' => $kategori === 'Wedding' ? 35_000_000 : 75_000,
        ]);
    }

    private function tambahLayanan(Pemesanan $p, string $kategori): void
    {
        $l = $this->layanan($kategori);
        $p->detail()->create(['layanan_id' => $l->id, 'jumlah' => 1, 'harga_satuan' => $l->harga, 'subtotal' => $l->harga]);
    }

    /**
     * Pesanan langsung lewat model (tanpa melewati form pemesanan), jadi TIDAK punya tahapan: sama seperti pesanan lama.
     * Berisi satu layanan dari kategori yang diminta ($kategori null = tanpa layanan).
     */
    private function pesanan(?Pelanggan $pel = null, ?string $kategori = 'Wedding', array $o = []): Pemesanan
    {
        $this->urut++;
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        $p = Pemesanan::create(array_merge([
            'kode' => sprintf('IKG-2026-%03d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel?->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji',
            'total_biaya' => 10_000_000, 'status_pemesanan' => 'Menunggu Konfirmasi',
        ], $o));

        if ($kategori) {
            $this->tambahLayanan($p, $kategori);
        }

        return $p;
    }

    /** Tahapan buatan tangan (judul => [selesai, catatan, selesai_pada]); urutan 1..n sesuai urutan pemanggilan. */
    private function tahap(Pemesanan $p, array $baris): void
    {
        $urutan = 0;
        foreach ($baris as $judul => $o) {
            $urutan++;
            MilestonePesanan::create([
                'pemesanan_id' => $p->id, 'judul' => $judul, 'urutan' => $urutan,
                'selesai' => $o[0] ?? false, 'catatan' => $o[1] ?? null, 'selesai_pada' => $o[2] ?? null,
            ]);
        }
    }

    private function tahapan(Pemesanan $p, string $judul): MilestonePesanan
    {
        return $p->milestone()->where('judul', $judul)->firstOrFail();
    }

    private function judul(Pemesanan $p): array
    {
        return $p->milestone()->pluck('judul')->all();
    }

    private function urutan(Pemesanan $p): array
    {
        return $p->milestone()->pluck('urutan')->all();
    }

    /** Potret seluruh tahapan satu pesanan, untuk membuktikan tidak ada yang berubah. */
    private function potret(Pemesanan $p): array
    {
        return $p->milestone()->get(['id', 'pemesanan_id', 'judul', 'urutan', 'selesai', 'catatan', 'selesai_pada'])->toArray();
    }

    private function urlShow(Pemesanan $p): string
    {
        return route('admin.pemesanan.show', $p);
    }

    private function urlKembali(Pemesanan $p): string
    {
        return $this->urlShow($p) . '#checklist-kesiapan';
    }

    /** Kelima endpoint kelola milestone: nama => [metode, url, data valid]. */
    private function endpoint(Pemesanan $p, MilestonePesanan $m): array
    {
        return [
            'bawaan' => ['post', route('admin.pemesanan.milestone.bawaan', $p), []],
            'tambah' => ['post', route('admin.pemesanan.milestone.store', $p), ['judul_tahap' => 'Tahap Baru']],
            'selesai' => ['patch', route('admin.pemesanan.milestone.selesai', [$p, $m]), ['selesai' => 1]],
            'catatan' => ['patch', route('admin.pemesanan.milestone.catatan', [$p, $m]), ['catatan_tahap' => 'Diubah']],
            'hapus' => ['delete', route('admin.pemesanan.milestone.destroy', [$p, $m]), []],
        ];
    }

    /* =====================================================================
     *  AKSES: tamu dan pelanggan non-admin
     * ===================================================================== */

    public function test_semua_rute_kelola_milestone_berada_di_balik_middleware_auth(): void
    {
        foreach (['bawaan', 'store', 'selesai', 'catatan', 'destroy'] as $aksi) {
            $rute = Route::getRoutes()->getByName("admin.pemesanan.milestone.$aksi");

            $this->assertNotNull($rute, "Rute admin.pemesanan.milestone.$aksi tidak ditemukan");
            $this->assertContains('auth', $rute->gatherMiddleware(), "Rute $aksi harus dilindungi middleware auth");
        }
    }

    public function test_tamu_ditolak_di_semua_endpoint_dan_tidak_ada_yang_berubah(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [false, 'Catatan awal'], 'Tahap Dua' => [true, null, '2026-11-20 03:00:00']]);
        $m = $this->tahapan($p, 'Tahap Satu');
        $sebelum = $this->potret($p);

        foreach ($this->endpoint($p, $m) as $nama => [$metode, $url, $data]) {
            $this->{$metode}($url, $data)->assertRedirect(route('admin.login'));
        }
        $this->get($this->urlShow($p))->assertRedirect(route('admin.login'));

        $this->assertEquals($sebelum, $this->potret($p), 'Tamu tidak boleh mengubah tahapan');
    }

    public function test_pelanggan_non_admin_ditolak_di_semua_endpoint_dan_tidak_ada_yang_berubah(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);   // bahkan pemilik pesanan sendiri
        $this->tahap($p, ['Tahap Satu' => [false, 'Catatan awal'], 'Tahap Dua' => [false]]);
        $m = $this->tahapan($p, 'Tahap Satu');
        $sebelum = $this->potret($p);

        // actingAs(..., 'pelanggan') juga menjadikan 'pelanggan' guard bawaan di dalam test. Di produksi guard bawaan
        // tetap 'web' (admin) dan sesi pelanggan hanya mengisi guard 'pelanggan', jadi kembalikan agar test setia pada produksi.
        $this->actingAs($pel, 'pelanggan');
        auth()->shouldUse('web');
        $this->assertTrue(auth('pelanggan')->check());
        $this->assertFalse(auth('web')->check());

        foreach ($this->endpoint($p, $m) as $nama => [$metode, $url, $data]) {
            $this->{$metode}($url, $data)->assertRedirect(route('admin.login'));
        }
        $this->get($this->urlShow($p))->assertRedirect(route('admin.login'));

        $this->assertEquals($sebelum, $this->potret($p), 'Pelanggan tidak boleh mengubah tahapan');
    }

    /* =====================================================================
     *  TAMPILAN di halaman detail pesanan admin
     * ===================================================================== */

    public function test_halaman_detail_admin_menampilkan_checklist_dengan_progres_dan_aksi(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, [
            'Tahap Satu' => [true, 'Berkas lengkap diterima', '2026-11-20 03:00:00'],
            'Tahap Dua' => [true, null, '2026-11-22 08:30:00'],
            'Tahap Tiga' => [false, 'Sedang disiapkan oleh tim'],
            'Tahap Empat' => [false],
        ]);

        $this->sebagaiAdmin()->get($this->urlShow($p))->assertOk()
            ->assertSee('Checklist Kesiapan Acara')
            ->assertSee('id="checklist-kesiapan"', false)
            ->assertSee('role="progressbar"', false)
            ->assertSee('aria-valuenow="50"', false)
            ->assertSee('width: 50%', false)
            ->assertSee('2 dari 4 tahapan selesai')
            ->assertSeeInOrder(['Tahap Satu', 'Tahap Dua', 'Tahap Tiga', 'Tahap Empat'])
            ->assertSee('Berkas lengkap diterima')
            ->assertSee('Sedang disiapkan oleh tim')
            ->assertSee('Selesai pada ')
            ->assertSee('Tandai selesai')           // untuk tahapan yang belum selesai
            ->assertSee('Batalkan selesai')         // untuk tahapan yang sudah selesai
            ->assertSee('Ubah catatan')
            ->assertSee('Tambah catatan')
            ->assertSee('Tambah Tahapan')
            ->assertSee('/milestone', false)
            ->assertDontSee('Buat Tahapan Bawaan');  // sudah punya tahapan
        // Tepat satu tahapan berjalan: yang belum selesai paling awal.
        $this->assertSame(1, substr_count($this->sebagaiAdmin()->get($this->urlShow($p))->getContent(), 'aria-current="step"'));
    }

    public function test_daftar_tahapan_tampil_menurut_urutan_lalu_id(): void
    {
        $p = $this->pesanan($this->pelanggan());
        // Dibuat dengan urutan id yang berbeda dari urutan tampil: Charlie lebih dulu, tetapi urutannya paling akhir.
        foreach ([['Charlie', 2], ['Alpha', 1], ['Bravo', 1]] as [$judul, $urutan]) {
            MilestonePesanan::create(['pemesanan_id' => $p->id, 'judul' => $judul, 'urutan' => $urutan, 'selesai' => false]);
        }

        $this->assertSame(['Alpha', 'Bravo', 'Charlie'], $this->judul($p));
        $this->sebagaiAdmin()->get($this->urlShow($p))->assertOk()->assertSeeInOrder(['Alpha', 'Bravo', 'Charlie']);
    }

    public function test_pesanan_tanpa_tahapan_menampilkan_tombol_tahapan_bawaan_tanpa_membuatnya(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $this->sebagaiAdmin()->get($this->urlShow($p))->assertOk()
            ->assertSee('Checklist Kesiapan Acara')
            ->assertSee('Buat Tahapan Bawaan')
            ->assertSee('/milestone/bawaan', false)
            ->assertDontSee('role="progressbar"', false);

        // Hanya membuka halaman admin tidak membuat tahapan (berbeda dari halaman status pelanggan).
        $this->assertSame(0, $p->milestone()->count());
    }

    public function test_isi_checklist_selalu_ter_escape_di_halaman_admin(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $judul = '<b>Judul "Emas"</b>';
        $catatan = '<script>alert("x")</script> Catatan';
        $this->tahap($p, [$judul => [true, $catatan, '2026-11-20 03:00:00'], 'Tahap Dua' => [false, '<i>kursif</i>']]);

        $this->sebagaiAdmin()->get($this->urlShow($p))->assertOk()
            ->assertSee(e($judul), false)->assertDontSee('<b>Judul', false)
            ->assertSee(e($catatan), false)->assertDontSee('<script>alert("x")</script>', false)
            ->assertSee(e('<i>kursif</i>'), false)->assertDontSee('<i>kursif</i>', false);
    }

    public function test_pesanan_dibatalkan_menampilkan_checklist_beku_tanpa_form_kelola(): void
    {
        $p = $this->pesanan($this->pelanggan(), 'Wedding', ['status_pemesanan' => 'Dibatalkan']);
        $this->tahap($p, ['Tahap Satu' => [true, null, '2026-11-20 03:00:00'], 'Tahap Dua' => [false]]);

        $this->sebagaiAdmin()->get($this->urlShow($p))->assertOk()
            ->assertSee('Checklist Kesiapan Acara')
            ->assertSee('Tahap Satu')->assertSee('Tahap Dua')
            ->assertSee('Dihentikan')
            ->assertSee('dibekukan')
            ->assertDontSee('/milestone', false)      // tidak ada form kelola satu pun
            ->assertDontSee('Tambah Tahapan')
            ->assertDontSee('Tandai selesai');

        // Pesanan batal tanpa tahapan juga tidak menawarkan tahapan bawaan.
        $kosong = $this->pesanan($this->pelanggan(), 'Wedding', ['status_pemesanan' => 'Dibatalkan']);
        $this->sebagaiAdmin()->get($this->urlShow($kosong))->assertOk()->assertDontSee('Buat Tahapan Bawaan');
    }

    public function test_form_tambah_menampilkan_galat_dan_mempertahankan_isian_lewat_old(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [false]]);
        $panjang = str_repeat('a', 151);

        $res = $this->sebagaiAdmin()->from($this->urlShow($p))->followingRedirects()->post(route('admin.pemesanan.milestone.store', $p), [
            'judul_tahap' => $panjang, 'catatan_tahap_baru' => 'Catatan <i>lama</i>', 'urutan_tahap' => 3,
        ])->assertOk();

        $res->assertSee('Judul tahapan maksimal 150 karakter.')
            ->assertSee($panjang, false)                                  // judul lama dipertahankan
            ->assertSee('Catatan &lt;i&gt;lama&lt;/i&gt;', false)         // catatan lama dipertahankan dan ter-escape
            ->assertSee('id="urutan_tahap" name="urutan_tahap" type="number" min="1" value="3"', false);
        // Panel "Tambah tahapan baru" terbuka sendiri agar galatnya terlihat.
        $this->assertMatchesRegularExpression('/id="tambah-tahap"[^>]*\bopen\b/', $res->getContent());
        $this->assertSame(1, $p->milestone()->count());
    }

    public function test_galat_catatan_hanya_tampil_pada_baris_tahapan_yang_dikirim(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [false], 'Tahap Dua' => [false]]);
        $dua = $this->tahapan($p, 'Tahap Dua');
        $panjang = str_repeat('x', 501);

        $res = $this->sebagaiAdmin()->from($this->urlShow($p))->followingRedirects()->patch(
            route('admin.pemesanan.milestone.catatan', [$p, $dua]),
            ['_tahap' => $dua->id, 'catatan_tahap' => $panjang]
        )->assertOk();

        $res->assertSee('Catatan maksimal 500 karakter.');
        // Isian lama hanya muncul sekali (di baris Tahap Dua), tidak di baris Tahap Satu.
        $this->assertSame(1, substr_count($res->getContent(), $panjang));
        $this->assertNull($dua->fresh()->catatan);
    }

    /* =====================================================================
     *  TAHAPAN BAWAAN untuk pesanan lama
     * ===================================================================== */

    public function test_service_membuat_tahapan_bawaan_untuk_pesanan_lama_dan_idempoten(): void
    {
        $service = app(MilestonePesananService::class);
        $p = $this->pesanan($this->pelanggan(), 'Wedding');
        $jumlah = count(MilestonePesananService::TAHAPAN['Wedding']);

        $this->assertSame(0, $p->milestone()->count());
        $this->assertSame($jumlah, $service->buatBawaan($p));
        $this->assertSame(0, $service->buatBawaan($p));
        $this->assertSame(MilestonePesananService::TAHAPAN['Wedding'], $this->judul($p));
    }

    public function test_admin_membuat_tahapan_bawaan_wedding_untuk_pesanan_lama(): void
    {
        $p = $this->pesanan($this->pelanggan(), 'Wedding');

        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.bawaan', $p))
            ->assertRedirect($this->urlKembali($p))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok', fn ($v) => str_contains($v, '8 tahapan bawaan dibuat'));

        $this->assertSame(MilestonePesananService::TAHAPAN['Wedding'], $this->judul($p));
        $this->assertSame(range(1, 8), $this->urutan($p));
        // Pesanan Menunggu Konfirmasi: hanya "Pesanan diterima" yang selesai.
        $this->assertSame(['Pesanan diterima'], $p->milestone()->where('selesai', true)->pluck('judul')->all());
    }

    public function test_admin_membuat_tahapan_bawaan_catering_dan_campuran(): void
    {
        $catering = $this->pesanan($this->pelanggan(), 'Catering');
        $campuran = $this->pesanan($this->pelanggan(), 'Wedding');
        $this->tambahLayanan($campuran, 'Catering');

        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.bawaan', $catering))->assertSessionHasNoErrors();
        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.bawaan', $campuran))->assertSessionHasNoErrors();

        $this->assertSame(MilestonePesananService::TAHAPAN['Catering'], $this->judul($catering));
        $this->assertContains('Belanja bahan & persiapan dapur', $this->judul($catering));
        $this->assertNotContains('Pemilihan dekorasi & rias', $this->judul($catering));

        $judul = $this->judul($campuran);
        $this->assertCount(count(MilestonePesananService::TAHAPAN['Wedding']) + 1, $judul);
        $this->assertSame('Finalisasi menu & jumlah porsi catering', $judul[3]);
    }

    public function test_keadaan_awal_tahapan_bawaan_mengikuti_status_pesanan_lama(): void
    {
        $dikonfirmasi = $this->pesanan($this->pelanggan(), 'Wedding', ['status_pemesanan' => 'Dikonfirmasi']);
        $selesai = $this->pesanan($this->pelanggan(), 'Wedding', ['status_pemesanan' => 'Selesai']);

        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.bawaan', $dikonfirmasi))->assertSessionHasNoErrors();
        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.bawaan', $selesai))->assertSessionHasNoErrors();

        $this->assertSame(['Pesanan diterima', 'Pesanan dikonfirmasi tim'], $dikonfirmasi->milestone()->where('selesai', true)->pluck('judul')->all());
        $this->assertSame(8, $selesai->milestone()->where('selesai', true)->whereNotNull('selesai_pada')->count());
    }

    public function test_tahapan_bawaan_ditolak_bila_pesanan_sudah_punya_tahapan(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Khusus' => [false, 'Catatan khusus']]);
        $sebelum = $this->potret($p);

        $this->sebagaiAdmin()->from($this->urlShow($p))->post(route('admin.pemesanan.milestone.bawaan', $p))
            ->assertRedirect($this->urlShow($p))
            ->assertSessionHasErrors('milestone');

        $this->assertEquals($sebelum, $this->potret($p));   // tidak ada tahapan ganda, tidak ada yang ditimpa
    }

    public function test_tahapan_bawaan_ditolak_untuk_pesanan_dibatalkan(): void
    {
        $p = $this->pesanan($this->pelanggan(), 'Wedding', ['status_pemesanan' => 'Dibatalkan']);

        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.bawaan', $p))->assertSessionHasErrors('milestone');

        $this->assertSame(0, $p->milestone()->count());
    }

    /* =====================================================================
     *  TAMBAH tahapan
     * ===================================================================== */

    public function test_tambah_tanpa_posisi_menaruh_tahapan_di_urutan_paling_akhir(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [true, null, '2026-11-20 03:00:00'], 'Tahap Dua' => [false], 'Tahap Tiga' => [false]]);

        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.store', $p), [
            'judul_tahap' => 'Tahap Baru', 'catatan_tahap_baru' => 'Perlu persetujuan klien',
        ])->assertRedirect($this->urlKembali($p))->assertSessionHasNoErrors()->assertSessionHas('ok');

        $this->assertSame(['Tahap Satu', 'Tahap Dua', 'Tahap Tiga', 'Tahap Baru'], $this->judul($p));
        $this->assertSame([1, 2, 3, 4], $this->urutan($p));

        $baru = $this->tahapan($p, 'Tahap Baru');
        $this->assertFalse($baru->selesai);
        $this->assertNull($baru->selesai_pada);
        $this->assertSame('Perlu persetujuan klien', $baru->catatan);
        $this->assertEquals($p->id, $baru->pemesanan_id);
    }

    public function test_tambah_dengan_posisi_menyisipkan_dan_menggeser_sisanya(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [true, null, '2026-11-20 03:00:00'], 'Tahap Dua' => [false], 'Tahap Tiga' => [false]]);

        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.store', $p), ['judul_tahap' => 'Sisipan', 'urutan_tahap' => 2])
            ->assertSessionHasNoErrors();

        $this->assertSame(['Tahap Satu', 'Sisipan', 'Tahap Dua', 'Tahap Tiga'], $this->judul($p));
        $this->assertSame([1, 2, 3, 4], $this->urutan($p));

        // Posisi 1: paling depan.
        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.store', $p), ['judul_tahap' => 'Paling Depan', 'urutan_tahap' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame(['Paling Depan', 'Tahap Satu', 'Sisipan', 'Tahap Dua', 'Tahap Tiga'], $this->judul($p));
        $this->assertSame([1, 2, 3, 4, 5], $this->urutan($p));
    }

    public function test_posisi_di_luar_jangkauan_dipangkas_ke_paling_akhir(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [false], 'Tahap Dua' => [false]]);

        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.store', $p), ['judul_tahap' => 'Jauh', 'urutan_tahap' => 99])
            ->assertSessionHasNoErrors();

        $this->assertSame(['Tahap Satu', 'Tahap Dua', 'Jauh'], $this->judul($p));
        $this->assertSame([1, 2, 3], $this->urutan($p));
    }

    public function test_tambah_merapikan_urutan_yang_berlubang_atau_kembar(): void
    {
        $p = $this->pesanan($this->pelanggan());
        foreach ([['Lama A', 5], ['Lama B', 5], ['Lama C', 20]] as [$judul, $urutan]) {
            MilestonePesanan::create(['pemesanan_id' => $p->id, 'judul' => $judul, 'urutan' => $urutan, 'selesai' => false]);
        }

        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.store', $p), ['judul_tahap' => 'Baru'])->assertSessionHasNoErrors();

        $this->assertSame(['Lama A', 'Lama B', 'Lama C', 'Baru'], $this->judul($p));
        $this->assertSame([1, 2, 3, 4], $this->urutan($p));
    }

    public function test_tambah_memangkas_spasi_dan_menyimpan_catatan_kosong_sebagai_null(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.store', $p), [
            'judul_tahap' => '   Fitting busana   ', 'catatan_tahap_baru' => '   ',
        ])->assertSessionHasNoErrors();

        $t = $p->milestone()->firstOrFail();
        $this->assertSame('Fitting busana', $t->judul);
        $this->assertNull($t->catatan);
    }

    public function test_tambah_hanya_memengaruhi_pesanan_di_url(): void
    {
        $a = $this->pesanan($this->pelanggan());
        $b = $this->pesanan($this->pelanggan());
        $this->tahap($a, ['Tahap A' => [false]]);
        $this->tahap($b, ['Tahap B' => [false]]);
        $sebelumB = $this->potret($b);

        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.store', $a), ['judul_tahap' => 'Baru Untuk A'])->assertSessionHasNoErrors();

        $this->assertSame(['Tahap A', 'Baru Untuk A'], $this->judul($a));
        $this->assertEquals($sebelumB, $this->potret($b));
    }

    public function test_tambah_menolak_isian_tidak_valid_tanpa_membuat_tahapan(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [false]]);
        $url = route('admin.pemesanan.milestone.store', $p);

        $kasus = [
            'judul kosong' => [['judul_tahap' => ''], 'judul_tahap'],
            'judul hilang' => [[], 'judul_tahap'],
            'judul terlalu panjang' => [['judul_tahap' => str_repeat('a', 151)], 'judul_tahap'],
            'judul bukan teks' => [['judul_tahap' => ['x']], 'judul_tahap'],
            'catatan terlalu panjang' => [['judul_tahap' => 'Ok', 'catatan_tahap_baru' => str_repeat('c', 501)], 'catatan_tahap_baru'],
            'posisi nol' => [['judul_tahap' => 'Ok', 'urutan_tahap' => 0], 'urutan_tahap'],
            'posisi terlalu besar' => [['judul_tahap' => 'Ok', 'urutan_tahap' => 1000], 'urutan_tahap'],
            'posisi bukan angka' => [['judul_tahap' => 'Ok', 'urutan_tahap' => 'abc'], 'urutan_tahap'],
        ];

        foreach ($kasus as $nama => [$data, $kunci]) {
            $this->sebagaiAdmin()->post($url, $data)->assertSessionHasErrors($kunci);
        }

        $this->assertSame(['Tahap Satu'], $this->judul($p));
    }

    public function test_tambah_ditolak_setelah_mencapai_batas_jumlah_tahapan(): void
    {
        $p = $this->pesanan($this->pelanggan());
        for ($i = 1; $i <= MilestonePesananController::MAKS_TAHAPAN; $i++) {
            MilestonePesanan::create(['pemesanan_id' => $p->id, 'judul' => "Tahap $i", 'urutan' => $i, 'selesai' => false]);
        }

        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.store', $p), ['judul_tahap' => 'Kelebihan'])
            ->assertSessionHasErrors('milestone');

        $this->assertSame(MilestonePesananController::MAKS_TAHAPAN, $p->milestone()->count());
        $this->assertNotContains('Kelebihan', $this->judul($p));
    }

    /* =====================================================================
     *  TANDAI selesai / belum
     * ===================================================================== */

    public function test_tandai_selesai_mengisi_selesai_pada_dan_batalkan_mengosongkannya(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [false], 'Tahap Dua' => [false]]);
        $satu = $this->tahapan($p, 'Tahap Satu');
        $url = route('admin.pemesanan.milestone.selesai', [$p, $satu]);

        $sekarang = Carbon::parse('2026-11-30 10:15:00');
        $this->travelTo($sekarang);

        $this->sebagaiAdmin()->patch($url, ['selesai' => 1])
            ->assertRedirect($this->urlKembali($p))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok', 'Tahapan "Tahap Satu" ditandai selesai.');

        $satu->refresh();
        $this->assertTrue($satu->selesai);
        $this->assertNotNull($satu->selesai_pada);
        $this->assertTrue($satu->selesai_pada->equalTo($sekarang));

        // Dibatalkan: kembali belum selesai dan waktunya dikosongkan.
        $this->sebagaiAdmin()->patch($url, ['selesai' => 0])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok', 'Tahapan "Tahap Satu" dikembalikan menjadi belum selesai.');

        $satu->refresh();
        $this->assertFalse($satu->selesai);
        $this->assertNull($satu->selesai_pada);

        // Tahapan lain tidak tersentuh.
        $dua = $this->tahapan($p, 'Tahap Dua');
        $this->assertFalse($dua->selesai);
        $this->assertNull($dua->selesai_pada);
    }

    public function test_menandai_ulang_tahapan_selesai_tidak_menimpa_waktu_selesai_pertama(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [true, null, '2026-11-01 08:00:00']]);
        $satu = $this->tahapan($p, 'Tahap Satu');

        $this->travelTo(Carbon::parse('2026-11-30 10:15:00'));
        $this->sebagaiAdmin()->patch(route('admin.pemesanan.milestone.selesai', [$p, $satu]), ['selesai' => 1])->assertSessionHasNoErrors();

        $this->assertSame('2026-11-01 08:00:00', $satu->fresh()->selesai_pada->format('Y-m-d H:i:s'));
    }

    public function test_membatalkan_tahapan_yang_belum_selesai_tidak_error_dan_tetap_kosong(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [false]]);
        $satu = $this->tahapan($p, 'Tahap Satu');

        $this->sebagaiAdmin()->patch(route('admin.pemesanan.milestone.selesai', [$p, $satu]), ['selesai' => 0])->assertSessionHasNoErrors();

        $this->assertFalse($satu->fresh()->selesai);
        $this->assertNull($satu->fresh()->selesai_pada);
    }

    public function test_tandai_selesai_menolak_nilai_tidak_valid(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [false]]);
        $satu = $this->tahapan($p, 'Tahap Satu');
        $url = route('admin.pemesanan.milestone.selesai', [$p, $satu]);

        foreach (['hilang' => [], 'kosong' => ['selesai' => ''], 'teks' => ['selesai' => 'abc'], 'angka 2' => ['selesai' => 2], 'array' => ['selesai' => ['1']]] as $nama => $data) {
            $this->sebagaiAdmin()->patch($url, $data)->assertSessionHasErrors('selesai');
        }

        $this->assertFalse($satu->fresh()->selesai);
        $this->assertNull($satu->fresh()->selesai_pada);
    }

    public function test_progres_di_halaman_admin_dan_lini_masa_pelanggan_mengikuti_perubahan_admin(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->tahap($p, ['Tahap Satu' => [false], 'Tahap Dua' => [false]]);

        $this->sebagaiAdmin()->patch(route('admin.pemesanan.milestone.selesai', [$p, $this->tahapan($p, 'Tahap Satu')]), ['selesai' => 1])
            ->assertSessionHasNoErrors();

        $this->sebagaiAdmin()->get($this->urlShow($p))->assertOk()
            ->assertSee('1 dari 2 tahapan selesai')->assertSee('aria-valuenow="50"', false);

        // Pelanggan (baca-saja) langsung melihat hasilnya di halaman status.
        $this->actingAs($pel, 'pelanggan')->get(route('pemesanan.status', $p))->assertOk()
            ->assertSee('1 dari 2 tahapan selesai')->assertSee('Selesai pada ');
    }

    /* =====================================================================
     *  UBAH catatan
     * ===================================================================== */

    public function test_admin_mengubah_catatan_tanpa_menyentuh_status_selesai(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [true, 'Catatan lama', '2026-11-20 03:00:00'], 'Tahap Dua' => [false, 'Catatan dua']]);
        $satu = $this->tahapan($p, 'Tahap Satu');

        $this->sebagaiAdmin()->patch(route('admin.pemesanan.milestone.catatan', [$p, $satu]), ['catatan_tahap' => '  Dekorasi dipasang H-1 pukul 14.00  '])
            ->assertRedirect($this->urlKembali($p))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok', 'Catatan tahapan "Tahap Satu" diperbarui.');

        $satu->refresh();
        $this->assertSame('Dekorasi dipasang H-1 pukul 14.00', $satu->catatan);
        $this->assertTrue($satu->selesai);
        $this->assertSame('2026-11-20 03:00:00', $satu->selesai_pada->format('Y-m-d H:i:s'));
        $this->assertSame('Catatan dua', $this->tahapan($p, 'Tahap Dua')->catatan);   // tahapan lain tidak berubah
    }

    public function test_catatan_dikosongkan_menjadi_null(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [false, 'Catatan lama'], 'Tahap Dua' => [false, 'Catatan dua']]);
        $satu = $this->tahapan($p, 'Tahap Satu');
        $dua = $this->tahapan($p, 'Tahap Dua');

        $this->sebagaiAdmin()->patch(route('admin.pemesanan.milestone.catatan', [$p, $satu]), ['catatan_tahap' => ''])->assertSessionHasNoErrors();
        $this->sebagaiAdmin()->patch(route('admin.pemesanan.milestone.catatan', [$p, $dua]), ['catatan_tahap' => '   '])->assertSessionHasNoErrors();

        $this->assertNull($satu->fresh()->catatan);
        $this->assertNull($dua->fresh()->catatan);
    }

    public function test_catatan_menolak_isian_tidak_valid_dan_tidak_menghapus_catatan_lama(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [false, 'Catatan lama']]);
        $satu = $this->tahapan($p, 'Tahap Satu');
        $url = route('admin.pemesanan.milestone.catatan', [$p, $satu]);

        foreach (['terlalu panjang' => ['catatan_tahap' => str_repeat('c', 501)], 'hilang' => [], 'array' => ['catatan_tahap' => ['x']]] as $nama => $data) {
            $this->sebagaiAdmin()->patch($url, $data)->assertSessionHasErrors('catatan_tahap');
        }

        $this->assertSame('Catatan lama', $satu->fresh()->catatan);   // field hilang tidak boleh menghapus catatan tanpa sengaja
    }

    /* =====================================================================
     *  HAPUS tahapan
     * ===================================================================== */

    public function test_hapus_tahapan_merapikan_urutan_sisanya(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [true, null, '2026-11-20 03:00:00'], 'Tahap Dua' => [false], 'Tahap Tiga' => [false], 'Tahap Empat' => [false]]);
        $dua = $this->tahapan($p, 'Tahap Dua');

        $this->sebagaiAdmin()->delete(route('admin.pemesanan.milestone.destroy', [$p, $dua]))
            ->assertRedirect($this->urlKembali($p))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok', 'Tahapan "Tahap Dua" dihapus dari checklist.');

        $this->assertDatabaseMissing('milestone_pesanan', ['id' => $dua->id]);
        $this->assertSame(['Tahap Satu', 'Tahap Tiga', 'Tahap Empat'], $this->judul($p));
        $this->assertSame([1, 2, 3], $this->urutan($p));
        $this->assertTrue($this->tahapan($p, 'Tahap Satu')->selesai);   // status tahapan lain tetap
        $this->assertNotNull(Pemesanan::find($p->id));                  // pesanannya sendiri tidak ikut terhapus
    }

    public function test_menghapus_semua_tahapan_membuka_kembali_opsi_tahapan_bawaan(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [false]]);

        $this->sebagaiAdmin()->delete(route('admin.pemesanan.milestone.destroy', [$p, $this->tahapan($p, 'Tahap Satu')]))->assertSessionHasNoErrors();

        $this->assertSame(0, $p->milestone()->count());
        $this->sebagaiAdmin()->get($this->urlShow($p))->assertOk()->assertSee('Buat Tahapan Bawaan');
        $this->sebagaiAdmin()->post(route('admin.pemesanan.milestone.bawaan', $p))->assertSessionHasNoErrors();
        $this->assertSame(MilestonePesananService::TAHAPAN['Wedding'], $this->judul($p));
    }

    /* =====================================================================
     *  PERLINDUNGAN lintas-pesanan, pesanan dibatalkan, pesanan terhapus
     * ===================================================================== */

    public function test_tahapan_pesanan_lain_tidak_bisa_diubah_lewat_url_pesanan_ini(): void
    {
        $a = $this->pesanan($this->pelanggan());
        $b = $this->pesanan($this->pelanggan());
        $this->tahap($a, ['Tahap A' => [false, 'Catatan A']]);
        $this->tahap($b, ['Tahap B' => [false, 'Catatan B'], 'Tahap B2' => [false]]);
        $milikB = $this->tahapan($b, 'Tahap B');
        $sebelumA = $this->potret($a);
        $sebelumB = $this->potret($b);

        // URL pesanan A, tetapi milestone milik pesanan B.
        $this->sebagaiAdmin()->patch(route('admin.pemesanan.milestone.selesai', [$a, $milikB]), ['selesai' => 1])->assertNotFound();
        $this->sebagaiAdmin()->patch(route('admin.pemesanan.milestone.catatan', [$a, $milikB]), ['catatan_tahap' => 'Dibajak'])->assertNotFound();
        $this->sebagaiAdmin()->delete(route('admin.pemesanan.milestone.destroy', [$a, $milikB]))->assertNotFound();

        // Cek kepemilikan dilakukan sebelum validasi: data tidak valid pun tetap 404 (tidak membocorkan apa pun lewat galat).
        $this->sebagaiAdmin()->patch(route('admin.pemesanan.milestone.selesai', [$a, $milikB]), ['selesai' => 'abc'])->assertNotFound();

        $this->assertEquals($sebelumA, $this->potret($a));
        $this->assertEquals($sebelumB, $this->potret($b));
    }

    public function test_milestone_yang_tidak_ada_menghasilkan_404(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $url = fn (string $aksi) => "/admin/pemesanan/{$p->kode}/milestone/999999/$aksi";

        $this->sebagaiAdmin()->patch($url('selesai'), ['selesai' => 1])->assertNotFound();
        $this->sebagaiAdmin()->patch($url('catatan'), ['catatan_tahap' => 'x'])->assertNotFound();
        $this->sebagaiAdmin()->delete("/admin/pemesanan/{$p->kode}/milestone/999999")->assertNotFound();
    }

    public function test_semua_aksi_ditolak_untuk_pesanan_dibatalkan_dan_tahapan_tidak_berubah(): void
    {
        $p = $this->pesanan($this->pelanggan(), 'Wedding', ['status_pemesanan' => 'Dibatalkan']);
        $this->tahap($p, ['Tahap Satu' => [false, 'Catatan awal'], 'Tahap Dua' => [true, null, '2026-11-20 03:00:00']]);
        $m = $this->tahapan($p, 'Tahap Satu');
        $sebelum = $this->potret($p);

        foreach ($this->endpoint($p, $m) as $nama => [$metode, $url, $data]) {
            $this->sebagaiAdmin()->{$metode}($url, $data)->assertSessionHasErrors('milestone');
        }

        $this->assertEquals($sebelum, $this->potret($p));
    }

    public function test_pesanan_yang_dihapus_lunak_tidak_bisa_dikelola(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->tahap($p, ['Tahap Satu' => [false]]);
        $m = $this->tahapan($p, 'Tahap Satu');
        $endpoint = $this->endpoint($p, $m);
        $sebelum = $this->potret($p);

        $p->delete();   // soft delete

        foreach ($endpoint as $nama => [$metode, $url, $data]) {
            $this->sebagaiAdmin()->{$metode}($url, $data)->assertNotFound();
        }

        $this->assertEquals($sebelum, $this->potret($p));   // tidak ada tahapan yang berubah
    }
}
