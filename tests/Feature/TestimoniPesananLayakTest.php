<?php

namespace Tests\Feature;

use App\Models\{Klien, Layanan, Pelanggan, Pemesanan, Testimoni};
use App\Services\KelayakanTestimoniService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Penyambungan kelayakan testimoni ke tampilan:
 *  - form di /testimoni memakai PILIHAN pesanan layak (bukan ketikan kode), dengan pre-select dari ?kode= dan old();
 *  - tombol "Beri Testimoni" di Akun Saya, Cek Pesanan, dan Status Pesanan hanya pada pesanan yang layak;
 *  - server tetap menolak pesanan tidak layak walau nilai pilihan dimanipulasi.
 */
class TestimoniPesananLayakTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false]);
    }

    private function pelanggan(): Pelanggan
    {
        $this->akun++;

        return Pelanggan::create([
            'nama' => 'Rina ' . $this->akun, 'email' => "rina{$this->akun}@ikes.test",
            'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ]);
    }

    /** $pel null = pesanan lama tanpa akun. */
    private function pesanan(?Pelanggan $pel, string $status = 'Selesai'): Pemesanan
    {
        $this->urut++;
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        return Pemesanan::create([
            'kode' => sprintf('IKG-2026-%03d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel?->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji',
            'total_biaya' => 35_000_000, 'status_pemesanan' => $status,
        ]);
    }

    private function denganLayanan(Pemesanan $p, string $nama = 'Wedding Lengkap'): Pemesanan
    {
        $l = Layanan::create(['nama' => $nama, 'kategori' => 'Wedding', 'deskripsi' => 'Paket uji', 'harga' => 35_000_000]);
        $p->detail()->create(['layanan_id' => $l->id, 'jumlah' => 1, 'harga_satuan' => 35_000_000, 'subtotal' => 35_000_000]);

        return $p;
    }

    private function sudahDitulis(Pemesanan $p, Pelanggan $pel): Pemesanan
    {
        $p->testimoni()->create(['pelanggan_id' => $pel->id, 'rating' => 5, 'isi' => 'Sudah ditulis sebelumnya.', 'status_tampil' => Testimoni::STATUS_MENUNGGU]);

        return $p;
    }

    private function kirim(Pelanggan $pel, string|array $kode, array $o = [])
    {
        return $this->actingAs($pel, 'pelanggan')->post('/testimoni', array_merge([
            'kode' => $kode, 'rating' => 5, 'isi' => 'Pelayanannya sangat memuaskan dan rapi.',
        ], $o));
    }

    /** Apakah <option> dengan kode ini ada dan terpilih (selected)? */
    private function terpilih(string $html, string $kode): bool
    {
        return (bool) preg_match('/<option value="' . preg_quote($kode, '/') . '"[^>]*\sselected\b/', $html);
    }

    private function urlBeriTestimoni(Pemesanan $p): string
    {
        return route('testimoni', ['kode' => $p->kode]);
    }

    /**
     * Akun A dengan satu pesanan layak dan berbagai pesanan yang TIDAK layak.
     *
     * @return array{akun: Pelanggan, layak: Pemesanan, tidakLayak: array<string, Pemesanan>}
     */
    private function skenario(): array
    {
        $a = $this->pelanggan();
        $layak = $this->pesanan($a);
        $terhapus = $this->pesanan($a);
        $terhapus->delete();

        return ['akun' => $a, 'layak' => $layak, 'tidakLayak' => [
            'sudah ditulis' => $this->sudahDitulis($this->pesanan($a), $a),
            'menunggu konfirmasi' => $this->pesanan($a, 'Menunggu Konfirmasi'),
            'dikonfirmasi' => $this->pesanan($a, 'Dikonfirmasi'),
            'dibatalkan' => $this->pesanan($a, 'Dibatalkan'),
            'terhapus' => $terhapus,
            'milik akun lain' => $this->pesanan($this->pelanggan()),
            'pesanan lama tanpa akun' => $this->pesanan(null),
        ]];
    }

    /* ---------- Form testimoni: daftar pilihan ---------- */

    public function test_form_menampilkan_hanya_pesanan_layak_milik_akun_sebagai_pilihan(): void
    {
        $a = $this->pelanggan();
        $lama = $this->pesanan($a);
        $baru = $this->pesanan($a);
        $s = $this->skenario();   // akun lain: pilihannya tidak boleh bocor ke $a

        $res = $this->actingAs($a, 'pelanggan')->get('/testimoni')->assertOk()
            ->assertSee('<select id="kode" name="kode"', false)
            ->assertDontSee('placeholder="IKG-2026-001"', false)     // tidak ada lagi input ketik kode
            ->assertSee('<option value="' . $lama->kode . '"', false)
            ->assertSee('<option value="' . $baru->kode . '"', false)
            ->assertSeeInOrder(['value="' . $baru->kode . '"', 'value="' . $lama->kode . '"'], false);   // terbaru dulu

        foreach ($s['tidakLayak'] as $p) {
            $res->assertDontSee('value="' . $p->kode . '"', false);
        }
        $res->assertDontSee('value="' . $s['layak']->kode . '"', false);   // layak, tetapi milik akun lain
    }

    public function test_pesanan_tidak_layak_tidak_muncul_di_pilihan(): void
    {
        $s = $this->skenario();

        $res = $this->actingAs($s['akun'], 'pelanggan')->get('/testimoni')->assertOk()
            ->assertSee('<option value="' . $s['layak']->kode . '"', false);

        foreach ($s['tidakLayak'] as $alasan => $p) {
            $this->assertStringNotContainsString('value="' . $p->kode . '"', $res->getContent(), "Pesanan '{$alasan}' tidak boleh jadi pilihan.");
        }
    }

    public function test_label_pilihan_memuat_tanggal_dan_layanan_dan_di_escape(): void
    {
        $a = $this->pelanggan();
        $p = $this->denganLayanan($this->pesanan($a), '<b>Paket "Emas"</b>');

        $this->actingAs($a, 'pelanggan')->get('/testimoni')->assertOk()
            ->assertSee(tgl_long($p->tanggal_acara))
            ->assertSee(e('<b>Paket "Emas"</b>'), false)
            ->assertDontSee('<b>Paket', false);
    }

    public function test_tanpa_pesanan_layak_form_diganti_penjelasan(): void
    {
        $a = $this->pelanggan();
        $this->pesanan($a, 'Dikonfirmasi');

        $this->actingAs($a, 'pelanggan')->get('/testimoni')->assertOk()
            ->assertSee('Belum ada pesanan yang dapat diberi testimoni')
            ->assertDontSee('name="kode"', false);
    }

    public function test_tamu_tidak_mendapat_form_pilihan(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $this->get('/testimoni?kode=' . $p->kode)->assertOk()
            ->assertSee(route('testimoni.kirim'), false)
            ->assertDontSee('id="fm"', false)
            ->assertDontSee('name="kode"', false)
            ->assertDontSee('value="' . $p->kode . '"', false);
    }

    /* ---------- Form testimoni: pre-select ---------- */

    public function test_pilihan_terpilih_otomatis_dari_parameter_kode(): void
    {
        $a = $this->pelanggan();
        $lain = $this->pesanan($a);
        $dituju = $this->pesanan($a);

        $res = $this->actingAs($a, 'pelanggan')->get('/testimoni?kode=' . $dituju->kode)->assertOk()
            ->assertSee('modal open', false);   // form langsung terbuka

        $html = $res->getContent();
        $this->assertTrue($this->terpilih($html, $dituju->kode));
        $this->assertFalse($this->terpilih($html, $lain->kode));
        $res->assertDontSee('Pesanan yang Anda tuju belum dapat diberi testimoni');
    }

    public function test_parameter_kode_huruf_kecil_dan_spasi_tetap_terpilih(): void
    {
        $a = $this->pelanggan();
        $p = $this->pesanan($a);

        $html = $this->actingAs($a, 'pelanggan')->get('/testimoni?kode=' . rawurlencode('  ' . strtolower($p->kode) . ' '))->assertOk()->getContent();

        $this->assertTrue($this->terpilih($html, $p->kode));
    }

    public function test_parameter_kode_pesanan_tidak_layak_diabaikan_dengan_catatan_umum(): void
    {
        $s = $this->skenario();
        $kodeTidakLayak = collect($s['tidakLayak'])->map->kode->values()->push('IKG-2000-999');

        foreach ($kodeTidakLayak as $kode) {
            $res = $this->actingAs($s['akun'], 'pelanggan')->get('/testimoni?kode=' . $kode)->assertOk()
                ->assertSee('Pesanan yang Anda tuju belum dapat diberi testimoni')
                ->assertSee('modal open', false);

            $this->assertDoesNotMatchRegularExpression('/<option[^>]*\sselected\b/', $res->getContent(), "Kode {$kode} tidak boleh terpilih.");
            $res->assertDontSee('value="' . $kode . '"', false);   // tidak dipantulkan ke halaman
        }
    }

    public function test_parameter_kode_berupa_array_tidak_merusak_halaman(): void
    {
        $a = $this->pelanggan();
        $this->pesanan($a);

        $res = $this->actingAs($a, 'pelanggan')->get('/testimoni?kode[]=x&kode[]=y')->assertOk();

        $this->assertDoesNotMatchRegularExpression('/<option[^>]*\sselected\b/', $res->getContent());
    }

    /* ---------- Form testimoni: old() dan pesan error ---------- */

    public function test_old_input_dan_pilihan_dipertahankan_setelah_validasi_gagal(): void
    {
        $a = $this->pelanggan();
        $lain = $this->pesanan($a);
        $dipilih = $this->pesanan($a);

        // followingRedirects(): sama seperti KonfirmasiPembayaranUiTest, galat dan old() dibaca dari halaman hasil redirect.
        $res = $this->actingAs($a, 'pelanggan')->from('/testimoni')->followingRedirects()
            ->post('/testimoni', ['kode' => $dipilih->kode, 'rating' => 4, 'isi' => 'pendek'])
            ->assertOk()
            ->assertSee('modal open', false)
            ->assertSee('Testimoni minimal 10 karakter.')
            ->assertSee('>pendek</textarea>', false);

        $this->assertTrue($this->terpilih($res->getContent(), $dipilih->kode));
        $this->assertFalse($this->terpilih($res->getContent(), $lain->kode));
        $this->assertSame(0, Testimoni::count());
    }

    public function test_pesan_error_kelayakan_tampil_di_form_dan_nilai_manipulasi_tidak_terpilih(): void
    {
        $a = $this->pelanggan();
        $this->pesanan($a);                       // supaya form (bukan keadaan kosong) yang dirender
        $milikB = $this->pesanan($this->pelanggan());

        $res = $this->actingAs($a, 'pelanggan')->from('/testimoni')->followingRedirects()
            ->post('/testimoni', ['kode' => $milikB->kode, 'rating' => 5, 'isi' => 'Pelayanannya sangat memuaskan dan rapi.'])
            ->assertOk()
            ->assertSee(KelayakanTestimoniService::PESAN_TIDAK_DITEMUKAN)
            ->assertSee('modal open', false);

        $this->assertDoesNotMatchRegularExpression('/<option[^>]*\sselected\b/', $res->getContent());
        $res->assertDontSee('value="' . $milikB->kode . '"', false);
        $this->assertSame(0, Testimoni::count());
    }

    /* ---------- Server tetap menegakkan kelayakan ---------- */

    public function test_server_menolak_nilai_pilihan_yang_dimanipulasi(): void
    {
        $s = $this->skenario();
        $kode = collect($s['tidakLayak'])->map->kode->values()->push('IKG-2000-999');   // 8 kiriman, di bawah batas throttle
        $awal = Testimoni::count();

        foreach ($kode as $k) {
            $this->kirim($s['akun'], $k)->assertSessionHasErrors('kode');
        }

        $this->assertSame($awal, Testimoni::count());
    }

    public function test_kode_kosong_atau_array_ditolak_dan_pesanan_layak_tetap_bisa_dikirim(): void
    {
        $a = $this->pelanggan();
        $p = $this->pesanan($a);

        $this->kirim($a, '')->assertSessionHasErrors(['kode' => 'Pilih pesanan yang ingin diberi testimoni.']);
        $this->kirim($a, ['x'])->assertSessionHasErrors('kode');
        $this->assertSame(0, Testimoni::count());

        $this->kirim($a, $p->kode)->assertRedirect(route('testimoni'))->assertSessionHasNoErrors();

        $t = Testimoni::firstOrFail();
        $this->assertSame($p->id, $t->pemesanan_id);
        $this->assertSame($a->id, $t->pelanggan_id);
        $this->assertSame(Testimoni::STATUS_MENUNGGU, $t->status_tampil);
    }

    public function test_pesanan_hilang_dari_pilihan_setelah_testimoninya_dikirim(): void
    {
        $a = $this->pelanggan();
        $p = $this->pesanan($a);

        $this->actingAs($a, 'pelanggan')->get('/testimoni')->assertSee('<option value="' . $p->kode . '"', false);
        $this->kirim($a, $p->kode)->assertSessionHasNoErrors();

        $this->get('/testimoni')->assertOk()
            ->assertDontSee('value="' . $p->kode . '"', false)
            ->assertSee('Belum ada pesanan yang dapat diberi testimoni');
    }

    /* ---------- Tombol "Beri Testimoni" ---------- */

    public function test_akun_menampilkan_tombol_hanya_pada_pesanan_layak(): void
    {
        $s = $this->skenario();

        $res = $this->actingAs($s['akun'], 'pelanggan')->get('/akun')->assertOk()
            ->assertSee($this->urlBeriTestimoni($s['layak']), false);

        foreach ($s['tidakLayak'] as $alasan => $p) {
            $this->assertStringNotContainsString($this->urlBeriTestimoni($p), $res->getContent(), "Pesanan '{$alasan}' tidak boleh punya tombol.");
        }
        $this->assertSame(1, substr_count($res->getContent(), 'Beri Testimoni'));
    }

    public function test_cek_pesanan_menampilkan_tombol_hanya_pada_pesanan_layak(): void
    {
        $s = $this->skenario();

        $res = $this->actingAs($s['akun'], 'pelanggan')->get('/cek-pesanan')->assertOk()
            ->assertSee($this->urlBeriTestimoni($s['layak']), false);

        foreach ($s['tidakLayak'] as $alasan => $p) {
            $this->assertStringNotContainsString($this->urlBeriTestimoni($p), $res->getContent(), "Pesanan '{$alasan}' tidak boleh punya tombol.");
        }
        $this->assertSame(1, substr_count($res->getContent(), 'Beri Testimoni'));
    }

    public function test_status_pesanan_menampilkan_tombol_hanya_bila_layak(): void
    {
        $s = $this->skenario();
        $akun = $s['akun'];

        $this->actingAs($akun, 'pelanggan')->get('/cek-pesanan/' . $s['layak']->kode)->assertOk()
            ->assertSee($this->urlBeriTestimoni($s['layak']), false)
            ->assertSee('Beri Testimoni');

        // Hanya pesanan milik akun yang halaman statusnya bisa dibuka (lainnya 403 dan diuji di CekPesananTest).
        foreach (['sudah ditulis', 'menunggu konfirmasi', 'dikonfirmasi', 'dibatalkan'] as $alasan) {
            $p = $s['tidakLayak'][$alasan];

            $html = $this->actingAs($akun, 'pelanggan')->get('/cek-pesanan/' . $p->kode)->assertOk()
                ->assertDontSee('Beri Testimoni')->getContent();
            $this->assertStringNotContainsString($this->urlBeriTestimoni($p), $html, "Pesanan '{$alasan}' tidak boleh punya tombol.");
        }
    }

    public function test_tautan_tombol_membuka_form_dengan_pesanan_terpilih_dan_tombol_hilang_setelah_terkirim(): void
    {
        $a = $this->pelanggan();
        $p = $this->pesanan($a);
        $this->pesanan($a);   // pesanan layak lain agar pre-select terlihat jelas

        $this->actingAs($a, 'pelanggan')->get('/akun')->assertSee($this->urlBeriTestimoni($p), false);

        $html = $this->get($this->urlBeriTestimoni($p))->assertOk()->getContent();
        $this->assertTrue($this->terpilih($html, $p->kode));

        $this->kirim($a, $p->kode)->assertSessionHasNoErrors();

        $this->get('/akun')->assertOk()
            ->assertDontSee($this->urlBeriTestimoni($p), false)
            ->assertSee('Testimoni:');   // diganti status testimoni (Menunggu)
        $this->get('/cek-pesanan/' . $p->kode)->assertOk()->assertDontSee('Beri Testimoni');
    }

    /* ---------- Service ---------- */

    public function test_id_pesanan_layak_sama_dengan_pesanan_layak(): void
    {
        $s = $this->skenario();
        $service = app(KelayakanTestimoniService::class);

        $this->assertSame([$s['layak']->id], $service->idPesananLayak($s['akun']));
        $this->assertSame($service->pesananLayak($s['akun'])->pluck('id')->all(), $service->idPesananLayak($s['akun']));
    }
}
