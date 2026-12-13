<?php

namespace Tests\Feature;

use App\Models\{Klien, Layanan, MilestonePesanan, Pelanggan, Pemesanan};
use App\Services\MilestonePesananService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tahap 5F-1: checklist kesiapan acara dan lini masa status pesanan di sisi pelanggan (client/status.blade.php).
 *
 * Yang diuji: tahapan bawaan dibuat otomatis saat pesanan dibuat (Wedding, Catering, dan campuran); pesanan lama tanpa
 * tahapan ditangani aman (dilengkapi saat halaman status dibuka, atau tanpa kartu bila gagal/dibatalkan); progress bar dan
 * lini masa (status Selesai/Berjalan/Menunggu, waktu selesai, catatan, escape); serta akses antar-akun.
 * Pengelolaan tahapan oleh admin bukan bagian tahap ini.
 */
class MilestonePesananTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Notifikasi Fonnte opsional; matikan agar test tidak pernah memanggil API sungguhan. Jendela tanggal dikunci seperti
        // di PengajuanRescheduleTest agar pesanan 45 hari lagi selalu layak (form reschedule tampil).
        config([
            'ikes.fonnte_token' => null,
            'ikes.pemesanan.h_min' => 30, 'ikes.pemesanan.h_maks' => 90,
            'ikes.pemesanan.reschedule_h_min' => 30, 'ikes.pemesanan.maks_per_tanggal' => 3,
        ]);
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

    private function layanan(string $kategori = 'Wedding', array $o = []): Layanan
    {
        return Layanan::create(array_merge([
            'nama' => "Layanan {$kategori}", 'kategori' => $kategori, 'deskripsi' => 'Paket uji',
            'harga' => $kategori === 'Wedding' ? 35_000_000 : 75_000,
        ], $o));
    }

    /** Kirim form pemesanan sebagai pelanggan (alur sungguhan: PemesananController@store). */
    private function kirim(Pelanggan $pel, array $items, array $o = [])
    {
        return $this->actingAs($pel, 'pelanggan')->post('/pemesanan', array_merge([
            'nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-7890', 'items' => $items,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(),
            'lokasi_acara' => 'Gedung Serbaguna Indramayu',
        ], $o));
    }

    /**
     * Pesanan langsung lewat model (tanpa melewati store), jadi TIDAK punya tahapan: sama seperti pesanan lama.
     * $pel null = pesanan lama tanpa akun. Berisi satu layanan dari kategori yang diminta ($kategori null = tanpa layanan).
     */
    private function pesanan(?Pelanggan $pel, ?string $kategori = 'Wedding', array $o = []): Pemesanan
    {
        $this->urut++;
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        $p = Pemesanan::create(array_merge([
            'kode' => sprintf('IKG-2026-%03d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel?->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji',
            'total_biaya' => 10_000_000, 'status_pemesanan' => 'Menunggu Konfirmasi',
        ], $o));

        if ($kategori) {
            $l = $this->layanan($kategori);
            $p->detail()->create(['layanan_id' => $l->id, 'jumlah' => 1, 'harga_satuan' => $l->harga, 'subtotal' => $l->harga]);
        }

        return $p;
    }

    /** Tahapan buatan tangan (judul => [selesai, catatan, selesai_pada]) untuk menguji tampilan. */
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

    private function halamanStatus(Pelanggan $pel, Pemesanan $p)
    {
        return $this->actingAs($pel, 'pelanggan')->get(route('pemesanan.status', $p));
    }

    private function judul(Pemesanan $p): array
    {
        return $p->milestone()->pluck('judul')->all();
    }

    /** Hanya bagian kartu Kesiapan Acara dari HTML halaman (dari kartu sampai akhir daftar tahapan), agar asersi tidak membaca kartu lain. */
    private function kartu(string $html): string
    {
        return \Illuminate\Support\Str::betweenFirst($html, 'id="kesiapan-acara"', '</ol>');
    }

    /* =====================================================================
     *  TAHAPAN BAWAAN OTOMATIS saat pesanan dibuat
     * ===================================================================== */

    public function test_pesanan_wedding_baru_otomatis_punya_tahapan_wedding(): void
    {
        $pel = $this->pelanggan();
        $this->kirim($pel, [['layanan_id' => $this->layanan('Wedding')->id, 'jumlah' => 1]])->assertRedirect();

        $p = Pemesanan::firstOrFail();
        $tahap = $p->milestone;

        $this->assertSame(MilestonePesananService::TAHAPAN['Wedding'], $tahap->pluck('judul')->all());
        $this->assertSame(range(1, count(MilestonePesananService::TAHAPAN['Wedding'])), $tahap->pluck('urutan')->all());
        // Hanya "Pesanan diterima" yang sudah selesai pada pesanan baru, lengkap dengan waktunya.
        $this->assertSame([true], $tahap->where('selesai', true)->pluck('selesai')->unique()->values()->all());
        $this->assertSame(1, $tahap->where('selesai', true)->count());
        $this->assertSame('Pesanan diterima', $tahap->first()->judul);
        $this->assertNotNull($tahap->first()->selesai_pada);
        $this->assertNull($tahap->last()->selesai_pada);
        $this->assertNull($tahap->first()->catatan);
    }

    public function test_pesanan_catering_baru_otomatis_punya_tahapan_catering(): void
    {
        $pel = $this->pelanggan();
        $this->kirim($pel, [['layanan_id' => $this->layanan('Catering')->id, 'jumlah' => 100]])->assertRedirect();

        $p = Pemesanan::firstOrFail();

        $this->assertSame(MilestonePesananService::TAHAPAN['Catering'], $this->judul($p));
        $this->assertSame(1, $p->milestone()->where('selesai', true)->count());
        // Tahapan khas catering ada, tahapan khas wedding tidak.
        $this->assertContains('Belanja bahan & persiapan dapur', $this->judul($p));
        $this->assertNotContains('Pemilihan dekorasi & rias', $this->judul($p));
    }

    public function test_pesanan_campuran_wedding_dan_catering_mendapat_tahapan_wedding_plus_menu_catering(): void
    {
        $pel = $this->pelanggan();
        $this->kirim($pel, [
            ['layanan_id' => $this->layanan('Wedding')->id, 'jumlah' => 1],
            ['layanan_id' => $this->layanan('Catering')->id, 'jumlah' => 50],
        ])->assertRedirect();

        $judul = $this->judul(Pemesanan::firstOrFail());

        $this->assertCount(count(MilestonePesananService::TAHAPAN['Wedding']) + 1, $judul);
        $this->assertSame('Finalisasi menu & jumlah porsi catering', $judul[3]);
        $this->assertSame('Konsultasi konsep & tema', $judul[2]);
    }

    public function test_tahapan_dibuat_satu_transaksi_dengan_pesanan(): void
    {
        $pel = $this->pelanggan();

        // Pemesanan ditolak validasi: tidak ada pesanan, jadi tidak ada tahapan yatim.
        $this->actingAs($pel, 'pelanggan')->from('/pemesanan')->post('/pemesanan', [
            'nama' => 'A', 'no_hp' => '123', 'items' => [['layanan_id' => 9999, 'jumlah' => 1]], 'tanggal_acara' => '2020-01-01',
        ])->assertSessionHasErrors();

        $this->assertDatabaseCount('pemesanan', 0);
        $this->assertDatabaseCount('milestone_pesanan', 0);
    }

    public function test_service_idempoten_dan_tidak_menggandakan_tahapan(): void
    {
        $service = app(MilestonePesananService::class);
        $p = $this->pesanan($this->pelanggan(), 'Wedding');
        $jumlah = count(MilestonePesananService::TAHAPAN['Wedding']);

        $this->assertSame($jumlah, $service->buatBawaan($p));
        $this->assertSame(0, $service->buatBawaan($p));
        $this->assertSame(0, $service->buatBawaan($p->fresh()));

        $this->assertSame($jumlah, $p->milestone()->count());
    }

    public function test_kategori_pesanan_tanpa_layanan_terbaca_dianggap_wedding(): void
    {
        $service = app(MilestonePesananService::class);

        $this->assertSame('Wedding', $service->kategoriPesanan($this->pesanan($this->pelanggan(), null)));
        $this->assertSame('Wedding', $service->kategoriPesanan($this->pesanan($this->pelanggan(), 'Wedding')));
        $this->assertSame('Catering', $service->kategoriPesanan($this->pesanan($this->pelanggan(), 'Catering')));
        // Kategori tidak dikenal memakai tahapan Wedding, tidak melempar galat.
        $this->assertSame(MilestonePesananService::TAHAPAN['Wedding'], $service->tahapanUntuk('Lainnya'));
    }

    /* =====================================================================
     *  PESANAN LAMA tanpa tahapan
     * ===================================================================== */

    public function test_ringkasan_pesanan_tanpa_tahapan_tidak_error(): void
    {
        $p = $this->pesanan($this->pelanggan(), 'Wedding');

        $r = app(MilestonePesananService::class)->ringkasan($p);

        $this->assertFalse($r['ada']);
        $this->assertSame(0, $r['persen']);
        $this->assertSame(0, $r['total']);
        $this->assertSame([], $r['tahap']);
        $this->assertDatabaseCount('milestone_pesanan', 0);   // ringkasan hanya membaca
    }

    public function test_pesanan_lama_menunggu_konfirmasi_dilengkapi_saat_halaman_status_dibuka(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, 'Wedding');
        $this->assertSame(0, $p->milestone()->count());

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Kesiapan Acara')
            ->assertSee('Pesanan diterima')
            ->assertSee('Konsultasi konsep & tema')
            ->assertSee('aria-valuenow="13"', false)      // 1 dari 8 tahapan (12,5% dibulatkan)
            ->assertSee('1 dari 8 tahapan selesai')
            ->assertSee('Berjalan');

        $this->assertSame(MilestonePesananService::TAHAPAN['Wedding'], $this->judul($p));
        $this->assertSame(1, $p->milestone()->where('selesai', true)->count());

        // Dibuka lagi: tidak membuat tahapan ganda.
        $this->halamanStatus($pel, $p)->assertOk();
        $this->assertSame(8, $p->milestone()->count());
    }

    public function test_pesanan_lama_catering_memakai_tahapan_catering(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, 'Catering');

        $this->halamanStatus($pel, $p)->assertOk()->assertSee('Finalisasi menu & jumlah porsi')->assertDontSee('Konsultasi konsep & tema');

        $this->assertSame(MilestonePesananService::TAHAPAN['Catering'], $this->judul($p));
    }

    public function test_keadaan_awal_pesanan_lama_mengikuti_statusnya(): void
    {
        $pel = $this->pelanggan();

        $dikonfirmasi = $this->pesanan($pel, 'Wedding', ['status_pemesanan' => 'Dikonfirmasi']);
        $this->halamanStatus($pel, $dikonfirmasi)->assertOk()->assertSee('aria-valuenow="25"', false)->assertSee('2 dari 8 tahapan selesai');

        $selesai = $this->pesanan($pel, 'Wedding', ['status_pemesanan' => 'Selesai']);
        $html = $this->halamanStatus($pel, $selesai)->assertOk()
            ->assertSee('aria-valuenow="100"', false)->assertSee('8 dari 8 tahapan selesai')->getContent();
        // Tidak ada tahapan tersisa di dalam kartu.
        $this->assertStringNotContainsString('Berjalan', $this->kartu($html));
        $this->assertStringNotContainsString('Menunggu', $this->kartu($html));
        $this->assertSame(8, $selesai->milestone()->where('selesai', true)->whereNotNull('selesai_pada')->count());
    }

    public function test_pesanan_lama_dibatalkan_tidak_dibuatkan_tahapan_dan_tanpa_kartu(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, 'Wedding', ['status_pemesanan' => 'Dibatalkan']);

        $this->halamanStatus($pel, $p)->assertOk()->assertDontSee('Kesiapan Acara');

        $this->assertSame(0, $p->milestone()->count());
    }

    public function test_pesanan_dibatalkan_yang_sudah_punya_tahapan_menampilkan_dihentikan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, 'Wedding');
        app(MilestonePesananService::class)->buatBawaan($p);
        $p->update(['status_pemesanan' => 'Dibatalkan']);

        $html = $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Kesiapan Acara')
            ->assertSee('Dihentikan')
            ->assertDontSee('aria-current="step"', false)->getContent();
        $this->assertStringNotContainsString('Berjalan', $this->kartu($html));
    }

    public function test_kegagalan_membuat_tahapan_tidak_merusak_halaman_status(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, 'Wedding');
        $this->partialMock(MilestonePesananService::class, function ($m) {
            $m->shouldReceive('buatBawaan')->once()->andThrow(new \RuntimeException('database sibuk'));
        });

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee($p->kode)                       // halaman utuh
            ->assertDontSee('Kesiapan Acara');           // hanya kartu lini masa yang absen

        $this->assertSame(0, $p->milestone()->count());
    }

    /* =====================================================================
     *  TAMPILAN: progress bar dan lini masa
     * ===================================================================== */

    public function test_progress_bar_dan_lini_masa_menampilkan_status_waktu_dan_catatan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->tahap($p, [
            'Tahap Satu' => [true, 'Berkas lengkap diterima', '2026-11-20 03:00:00'],
            'Tahap Dua' => [true, null, '2026-11-22 08:30:00'],
            'Tahap Tiga' => [false, 'Sedang disiapkan oleh tim'],
            'Tahap Empat' => [false],
        ]);
        $waktu = MilestonePesanan::where('judul', 'Tahap Satu')->firstOrFail()->selesai_pada->copy()->timezone('Asia/Jakarta')->translatedFormat('j M Y, H:i') . ' WIB';

        $res = $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Kesiapan Acara')
            // Progress bar: 2 dari 4 tahapan = 50%.
            ->assertSee('role="progressbar"', false)
            ->assertSee('aria-valuenow="50"', false)
            ->assertSee('aria-valuemin="0"', false)->assertSee('aria-valuemax="100"', false)
            ->assertSee('width: 50%', false)
            ->assertSee('50%')
            ->assertSee('2 dari 4 tahapan selesai')
            // Lini masa berurutan, dengan waktu selesai (WIB) dan catatan.
            ->assertSeeInOrder(['Tahap Satu', 'Tahap Dua', 'Tahap Tiga', 'Tahap Empat'])
            ->assertSee('Selesai pada ' . $waktu)
            ->assertSee('Berkas lengkap diterima')
            ->assertSee('Sedang disiapkan oleh tim')
            ->assertSee('Selesai')->assertSee('Berjalan')->assertSee('Menunggu');

        // Tepat satu tahapan berjalan (yang belum selesai paling awal), dan tahapan selesai tidak memakai penanda itu.
        $this->assertSame(1, substr_count($res->getContent(), 'aria-current="step"'));
        $this->assertSame(2, substr_count($res->getContent(), 'Selesai pada '));
    }

    public function test_tahapan_belum_selesai_tidak_menampilkan_waktu_walau_data_tidak_konsisten(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->tahap($p, [
            'Tahap Satu' => [true, null, '2020-03-04 03:00:00'],
            'Tahap Dua' => [false, null, '2020-03-09 03:00:00'],   // belum selesai tetapi punya waktu: diabaikan
        ]);

        $html = $this->halamanStatus($pel, $p)->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'Selesai pada '));
        $this->assertStringContainsString('4 Mar 2020', $html);
        $this->assertStringNotContainsString('9 Mar 2020', $html);
    }

    public function test_isi_lini_masa_selalu_ter_escape(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $judul = '<b>Judul "Emas"</b>';
        $catatan = '<script>alert("x")</script> Catatan';
        $this->tahap($p, [
            $judul => [true, $catatan, '2026-11-20 03:00:00'],
            'Tahap Dua' => [false, '<i>kursif</i>'],
        ]);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee(e($judul), false)->assertDontSee('<b>Judul', false)
            ->assertSee(e($catatan), false)->assertDontSee('<script>alert("x")</script>', false)
            ->assertSee(e('<i>kursif</i>'), false)->assertDontSee('<i>kursif</i>', false);
    }

    public function test_lini_masa_baca_saja_tanpa_form_atau_tombol_ubah(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        app(MilestonePesananService::class)->buatBawaan($p);

        $kartu = $this->kartu($this->halamanStatus($pel, $p)->assertOk()->getContent());

        $this->assertStringContainsString('Tahapan diperbarui oleh tim kami', $kartu);
        $this->assertStringContainsString('Pesanan diterima', $kartu);
        // Di dalam kartu tidak ada form, input, atau tombol yang bisa mengubah tahapan.
        $this->assertStringNotContainsString('<form', $kartu);
        $this->assertStringNotContainsString('<input', $kartu);
        $this->assertStringNotContainsString('<button', $kartu);
    }

    public function test_hanya_tahapan_pesanan_yang_dibuka_yang_tampil(): void
    {
        $pel = $this->pelanggan();
        $a = $this->pesanan($pel);
        $b = $this->pesanan($pel);
        $this->tahap($a, ['TAHAP-KHUSUS-PESANAN-A' => [true, null, '2026-11-20 03:00:00']]);
        $this->tahap($b, ['TAHAP-KHUSUS-PESANAN-B' => [false, 'CATATAN-PESANAN-B']]);

        $this->halamanStatus($pel, $a)->assertOk()->assertSee('TAHAP-KHUSUS-PESANAN-A')
            ->assertDontSee('TAHAP-KHUSUS-PESANAN-B')->assertDontSee('CATATAN-PESANAN-B');
        $this->halamanStatus($pel, $b)->assertOk()->assertSee('TAHAP-KHUSUS-PESANAN-B')
            ->assertDontSee('TAHAP-KHUSUS-PESANAN-A');
    }

    public function test_lini_masa_tidak_mengganggu_bagian_lain_halaman_status(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Kesiapan Acara')
            ->assertSee('Konfirmasi Pembayaran')                       // kartu pembayaran 4A tetap ada
            ->assertSee('id="formKonfirmasi"', false)
            ->assertSee('Ajukan Reschedule')                           // pengajuan reschedule 5C tetap ada
            ->assertSee('id="formReschedule"', false)
            ->assertSee('Ingin Mengubah Pesanan?')
            ->assertSee('Tanya via WhatsApp');
    }

    /* =====================================================================
     *  AKSES: tamu dan lintas akun
     * ===================================================================== */

    public function test_tamu_tidak_bisa_melihat_halaman_status_dan_tidak_memicu_pembuatan_tahapan(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $this->get(route('pemesanan.status', $p))
            ->assertRedirect(route('pelanggan.login'))
            ->assertSessionHas('pelanggan.intended', route('pemesanan.status', $p));

        $this->assertDatabaseCount('milestone_pesanan', 0);
    }

    public function test_pelanggan_lain_ditolak_403_dan_tahapan_tidak_bocor_atau_dibuat(): void
    {
        $pemilik = $this->pelanggan();
        $penyusup = $this->pelanggan();
        $dengan = $this->pesanan($pemilik);
        $tanpa = $this->pesanan($pemilik);
        $this->tahap($dengan, ['TAHAP-RAHASIA-PEMILIK' => [false, 'CATATAN-RAHASIA-PEMILIK']]);

        $this->halamanStatus($penyusup, $dengan)->assertForbidden()
            ->assertDontSee('TAHAP-RAHASIA-PEMILIK')->assertDontSee('CATATAN-RAHASIA-PEMILIK')->assertDontSee('Kesiapan Acara');

        // Pesanan lama milik orang lain yang belum punya tahapan: tetap 403 dan tidak dibuatkan tahapan oleh penyusup.
        $this->halamanStatus($penyusup, $tanpa)->assertForbidden();
        $this->assertSame(0, $tanpa->milestone()->count());

        // Halaman milik penyusup sendiri tidak memuat tahapan pesanan pemilik.
        $milikSendiri = $this->pesanan($penyusup);
        $this->halamanStatus($penyusup, $milikSendiri)->assertOk()->assertSee('Kesiapan Acara')
            ->assertDontSee('TAHAP-RAHASIA-PEMILIK')->assertDontSee('CATATAN-RAHASIA-PEMILIK');

        // Pemilik tetap bisa melihat tahapannya.
        $this->halamanStatus($pemilik, $dengan)->assertOk()->assertSee('TAHAP-RAHASIA-PEMILIK')->assertSee('CATATAN-RAHASIA-PEMILIK');
    }

    public function test_pesanan_lama_tanpa_akun_dan_kode_tidak_ada_mendapat_403_tanpa_membuat_tahapan(): void
    {
        $pel = $this->pelanggan();
        $lama = $this->pesanan(null);

        $this->halamanStatus($pel, $lama)->assertForbidden();
        $this->actingAs($pel, 'pelanggan')->get(route('pemesanan.status', 'IKG-2000-999'))->assertForbidden();

        $this->assertDatabaseCount('milestone_pesanan', 0);
    }
}
