<?php

namespace Tests\Feature;

use App\Models\{Admin, DetailPemesanan, ItemTambahan, Klien, Layanan, Pelanggan, Pemesanan};
use App\Services\AturanPemesananService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
- UI form pemesanan: custom request per layanan, pemilih peta (dengan fallback koordinat manual), aturan pemesanan,
- dan konsistensi tampilan custom request + tautan peta di ringkasan, Cek Pesanan, Akun Saya, dan detail admin.
- Perilaku JavaScript (Leaflet, pencarian) diuji manual di browser; test ini memastikan markup dan datanya benar.
 */
class FormPemesananUiTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false]);
    }

    private function hari(int $n): string
    {
        return now('Asia/Jakarta')->startOfDay()->addDays($n)->toDateString();
    }

    private function layanan(string $nama = 'Wedding Lengkap', string $kategori = 'Wedding', int $harga = 35_000_000): Layanan
    {
        return Layanan::create(['nama' => $nama, 'kategori' => $kategori, 'deskripsi' => 'Paket uji', 'harga' => $harga]);
    }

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
        return Admin::create(['nama' => 'Admin Uji', 'email' => 'uji@ikes.test', 'password' => 'rahasia123']);
    }

    /** Payload form lengkap dengan custom request dan dua titik peta; $o menimpa field mana pun. */
    private function data(Layanan $l, array $o = []): array
    {
        $this->urut++;

        return array_merge([
            'nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT),
            'alamat' => 'Jl. Mawar No. 1, Indramayu', 'alamat_lat' => '-6.3270000', 'alamat_lng' => '108.3200000',
            'items' => [['layanan_id' => $l->id, 'jumlah' => 1, 'custom_request' => 'Dekor warna emas']],
            'tanggal_acara' => $this->hari(45),
            'lokasi_acara' => 'Gedung Serbaguna', 'lokasi_detail' => 'Dekat alun-alun',
            'lokasi_lat' => '-6.2088000', 'lokasi_lng' => '106.8456000',
        ], $o);
    }

    private function kirim(Pelanggan $pel, array $data)
    {
        return $this->actingAs($pel, 'pelanggan')->post('/pemesanan', $data);
    }

    /* ---------- Form: custom request per layanan ---------- */

    public function test_form_menampilkan_custom_request_di_setiap_baris_layanan_tanpa_catatan_umum(): void
    {
        $l = $this->layanan();

        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/pemesanan?layanan=' . $l->id)->assertOk()
            ->assertSee('name="items[0][custom_request]"', false)
            ->assertSee('Custom request untuk layanan ini')
            ->assertSee('id="tplRow"', false)                                   // template baris untuk "Tambah layanan"
            ->assertSee('items[__I__][custom_request]', false)
            ->assertDontSee('name="catatan"', false)
            ->assertDontSee('Catatan Tambahan');
    }

    public function test_form_memuat_katalog_layanan_dengan_filter_dan_tombol_pilih(): void
    {
        $l = $this->layanan();
        $c = $this->layanan('Prasmanan', 'Catering', 75_000);
        $mati = $this->layanan('Paket Nonaktif');
        $mati->update(['aktif' => false]);

        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/pemesanan')->assertOk()
            ->assertSee('Lihat Semua Layanan &amp; Harga', false)
            ->assertSee('id="dlgKatalog"', false)
            ->assertSee('data-filter="Semua"', false)->assertSee('data-filter="Wedding"', false)->assertSee('data-filter="Catering"', false)
            ->assertSee('data-pilih-paket="' . $l->id . '"', false)
            ->assertSee('data-pilih-paket="' . $c->id . '"', false)
            ->assertDontSee('data-pilih-paket="' . $mati->id . '"', false);
    }

    public function test_form_memuat_pilihan_item_tambahan_aktif_dan_opsi_ketik_manual(): void
    {
        $this->layanan();
        ItemTambahan::create(['nama' => 'Photobooth', 'harga' => 1_500_000, 'satuan' => ItemTambahan::SATUAN_TETAP]);
        ItemTambahan::create(['nama' => 'Es Krim Lama', 'harga' => 5000, 'satuan' => ItemTambahan::SATUAN_PER_PORSI, 'kategori' => 'Catering', 'aktif' => false]);

        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/pemesanan')->assertOk()
            ->assertSee('data-pilih-benefit', false)
            ->assertSee('data-cari-item', false)
            ->assertSee('data-dihapus-daftar', false)
            ->assertSee('Lainnya (ketik manual)')
            ->assertSee('"nama":"Photobooth","harga":1500000', false)
            ->assertDontSee('Es Krim Lama');
    }

    public function test_form_menampilkan_aturan_pemesanan(): void
    {
        $l = $this->layanan();
        [$awal, $akhir] = app(AturanPemesananService::class)->jendela();
        // Tiga pemesanan pada tanggal yang sama = tanggal penuh.
        foreach (range(1, 3) as $n) {
            $k = Klien::create(['nama' => "Klien $n", 'no_hp' => "0813-0000-000$n"]);
            Pemesanan::create(['kode' => "IKG-2026-90$n", 'klien_id' => $k->id, 'tanggal_acara' => $this->hari(45), 'lokasi_acara' => 'Gedung Uji', 'total_biaya' => 1000]);
        }

        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/pemesanan')->assertOk()
            ->assertSee('Aturan Pemesanan')
            ->assertSeeInOrder(['Aturan Pemesanan', 'Data Pemesan'])               // banner aturan tampil di atas form, bukan hanya di sidebar
            ->assertSee(tgl_long($awal))->assertSee(tgl_long($akhir))
            ->assertSee('H-5')->assertSee('H-90')->assertSee('WIB')
            ->assertSee('3 pemesanan')->assertSee('2 layanan berbeda')->assertSee('1 pemesanan aktif')
            ->assertSee('Tanggal yang sudah penuh')->assertSee(tgl($this->hari(45)));
    }

    public function test_nilai_lama_dan_indeks_baris_terjaga_saat_validasi_gagal(): void
    {
        $l = $this->layanan();
        $pel = $this->pelanggan();
        // Indeks baris sengaja bukan 0 (baris pertama pernah dihapus di browser): pesan error dan nilai lama harus tetap cocok.
        $data = $this->data($l, ['lokasi_acara' => '', 'items' => [3 => ['layanan_id' => $l->id, 'jumlah' => 1, 'custom_request' => 'Warna emas']]]);

        $this->actingAs($pel, 'pelanggan')->from('/pemesanan')->post('/pemesanan', $data)
            ->assertRedirect('/pemesanan')->assertSessionHasErrors('lokasi_acara');

        $this->get('/pemesanan')->assertOk()
            ->assertSee('name="items[3][custom_request]"', false)
            ->assertSee('Warna emas')
            ->assertSee('Jl. Mawar No. 1, Indramayu')
            ->assertSee('value="-6.3270000"', false)->assertSee('value="108.3200000"', false)
            ->assertSee('value="-6.2088000"', false)->assertSee('value="106.8456000"', false)
            ->assertSee('Dekat alun-alun');
        $this->assertDatabaseCount('pemesanan', 0);
    }

    public function test_pesan_error_ditampilkan_pada_baris_layanan_yang_bermasalah(): void
    {
        $l = $this->layanan();
        $data = $this->data($l, ['items' => [2 => ['layanan_id' => 9999, 'jumlah' => 1, 'custom_request' => 'Tidak hilang']]]);

        // Tanpa assertSessionHasErrors() sebelum GET (menghabiskan flash error); pesan yang tampil di form sudah membuktikannya.
        $this->actingAs($this->pelanggan(), 'pelanggan')->from('/pemesanan')->post('/pemesanan', $data)
            ->assertRedirect('/pemesanan');

        $this->get('/pemesanan')->assertOk()
            ->assertSee('Layanan yang dipilih sudah tidak tersedia.')
            ->assertSee('Tidak hilang');
    }

    public function test_lebih_dari_dua_layanan_berbeda_ditolak_dan_pesannya_tampil(): void
    {
        $a = $this->layanan('Paket A');
        $b = $this->layanan('Paket B', 'Catering', 50_000);
        $c = $this->layanan('Paket C', 'Catering', 60_000);
        $data = $this->data($a, ['items' => [
            ['layanan_id' => $a->id, 'jumlah' => 1, 'custom_request' => 'Satu'],
            ['layanan_id' => $b->id, 'jumlah' => 50, 'custom_request' => 'Dua'],
            ['layanan_id' => $c->id, 'jumlah' => 50, 'custom_request' => 'Tiga'],
        ]]);

        $this->actingAs($this->pelanggan(), 'pelanggan')->from('/pemesanan')->post('/pemesanan', $data)
            ->assertSessionHasErrors('items');
        $this->assertDatabaseCount('pemesanan', 0);

        $this->get('/pemesanan')->assertOk()->assertSee('Maksimal 2 layanan berbeda');
    }

    /* ---------- Form: peta dan fallback manual ---------- */

    public function test_form_memuat_pemilih_peta_dengan_kolom_koordinat_manual(): void
    {
        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/pemesanan')->assertOk()
            ->assertSee('data-mode="alamat"', false)->assertSee('data-mode="lokasi"', false)
            ->assertSee('name="alamat_lat"', false)->assertSee('name="alamat_lng"', false)
            ->assertSee('name="lokasi_lat"', false)->assertSee('name="lokasi_lng"', false)
            ->assertSee('name="lokasi_detail"', false)
            ->assertSee('Isi koordinat secara manual')
            ->assertSee('js/peta-picker.js', false)
            // Alamat dan lokasi tetap kolom teks biasa yang bisa diisi tanpa peta.
            ->assertSee('id="alamat"', false)->assertSee('id="lokasi_acara"', false);
    }

    public function test_konfigurasi_peta_memakai_url_relatif_dan_pusat_dari_config(): void
    {
        config(['ikes.map' => ['lat' => -6.327, 'lng' => 108.32, 'zoom' => 13]]);

        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/pemesanan')->assertOk()
            ->assertSee('window.IKES_PETA', false)
            ->assertSee('\/peta\/cari', false)->assertSee('\/peta\/alamat', false)
            ->assertDontSee('localhost\/peta\/cari', false)                      // relatif: aman walau APP_URL berbeda dari host browser
            ->assertSee('"zoom":13', false);
    }

    public function test_koordinat_tidak_berpasangan_atau_di_luar_rentang_ditolak_dengan_pesan_di_form(): void
    {
        $l = $this->layanan();
        $pel = $this->pelanggan();

        // Catatan: jangan memanggil assertSessionHasErrors() di antara POST dan GET. Dengan serialisasi sesi 'json' assertion itu
        // membaca ulang sesi dan menghabiskan flash error, sehingga halaman berikutnya tampil tanpa pesan. Cukup pastikan
        // redirect, lalu periksa pesan yang benar-benar tampil di form.
        $this->actingAs($pel, 'pelanggan')->from('/pemesanan')
            ->post('/pemesanan', $this->data($l, ['alamat_lng' => '']))->assertRedirect('/pemesanan');
        $this->get('/pemesanan')->assertOk()->assertSee('Titik peta alamat Anda tidak valid');

        $this->actingAs($pel, 'pelanggan')->from('/pemesanan')
            ->post('/pemesanan', $this->data($l, ['lokasi_lat' => '91']))->assertRedirect('/pemesanan');
        $this->assertDatabaseCount('pemesanan', 0);

        $this->get('/pemesanan')->assertOk()->assertSee('Titik peta lokasi acara tidak valid');
    }

    public function test_koordinat_alamat_dan_lokasi_acara_tersimpan_dibulatkan_tujuh_desimal(): void
    {
        $l = $this->layanan();

        $this->kirim($this->pelanggan(), $this->data($l, [
            'alamat_lat' => '-6.32701234567', 'alamat_lng' => '108.32009876',
            'lokasi_lat' => '-6.2088', 'lokasi_lng' => '106.8456',
        ]))->assertSessionHasNoErrors();

        $k = Klien::firstOrFail();
        $p = Pemesanan::firstOrFail();
        $this->assertSame('Jl. Mawar No. 1, Indramayu', $k->alamat);
        $this->assertSame('-6.3270123', $k->alamat_lat);
        $this->assertSame('108.3200988', $k->alamat_lng);
        $this->assertSame('-6.2088000', $p->lokasi_lat);
        $this->assertSame('106.8456000', $p->lokasi_lng);
        $this->assertSame('Dekat alun-alun', $p->lokasi_detail);
        $this->assertNotNull($k->petaUrl());
        $this->assertNotNull($p->petaUrl());
    }

    public function test_pemesanan_tanpa_titik_peta_tetap_tersimpan(): void
    {
        $l = $this->layanan();

        $this->kirim($this->pelanggan(), $this->data($l, [
            'alamat_lat' => '', 'alamat_lng' => '', 'lokasi_lat' => '', 'lokasi_lng' => '',
        ]))->assertSessionHasNoErrors();

        $p = Pemesanan::with('klien')->firstOrFail();
        $this->assertNull($p->lokasi_lat);
        $this->assertNull($p->klien->alamat_lat);
        $this->assertNull($p->petaUrl());
    }

    public function test_tombol_salin_titik_hanya_ada_pada_peta_lokasi_acara(): void
    {
        $html = $this->actingAs($this->pelanggan(), 'pelanggan')->get('/pemesanan')->assertOk()
            ->assertSee('Salin titik dari Alamat Client')
            ->assertSee('data-salin-dari="alamat"', false)
            ->getContent();

        // Satu tombol saja, dan berada pada peta lokasi (bukan peta alamat yang menjadi sumbernya).
        $this->assertSame(1, substr_count($html, 'data-salin>'));
        $posisiAlamat = strpos($html, 'data-mode="alamat"');
        $posisiLokasi = strpos($html, 'data-mode="lokasi"');
        $posisiTombol = strpos($html, 'data-salin>');
        $this->assertGreaterThan($posisiLokasi, $posisiTombol);
        $this->assertGreaterThan($posisiAlamat, $posisiLokasi);
    }

    public function test_titik_yang_disalin_dari_alamat_ke_lokasi_acara_tersimpan_di_keduanya(): void
    {
        $l = $this->layanan();

        // Hasil klik "Salin titik dari Alamat Client": kolom lokasi berisi koordinat dan teks alamat yang sama dengan alamat client.
        $this->kirim($this->pelanggan(), $this->data($l, [
            'alamat_lat' => '-6.3270000', 'alamat_lng' => '108.3200000',
            'lokasi_acara' => 'Jl. Mawar No. 1, Indramayu', 'lokasi_detail' => 'Rumah mempelai',
            'lokasi_lat' => '-6.3270000', 'lokasi_lng' => '108.3200000',
        ]))->assertSessionHasNoErrors();

        $k = Klien::firstOrFail();
        $p = Pemesanan::firstOrFail();
        $this->assertSame('-6.3270000', $k->alamat_lat);
        $this->assertSame('108.3200000', $k->alamat_lng);
        $this->assertSame($k->alamat_lat, $p->lokasi_lat);
        $this->assertSame($k->alamat_lng, $p->lokasi_lng);
        $this->assertSame('Jl. Mawar No. 1, Indramayu', $p->lokasi_acara);
        $this->assertSame('Rumah mempelai', $p->lokasi_detail);
    }

    public function test_hanya_titik_lokasi_acara_yang_diisi_tersimpan_tanpa_titik_alamat(): void
    {
        $l = $this->layanan();

        $this->kirim($this->pelanggan(), $this->data($l, ['alamat_lat' => '', 'alamat_lng' => '']))->assertSessionHasNoErrors();

        $k = Klien::firstOrFail();
        $p = Pemesanan::firstOrFail();
        $this->assertNull($k->alamat_lat);
        $this->assertNull($k->alamat_lng);
        $this->assertNull($k->petaUrl());
        $this->assertSame('-6.2088000', $p->lokasi_lat);
        $this->assertSame('106.8456000', $p->lokasi_lng);
        $this->assertNotNull($p->petaUrl());
    }

    /* ---------- Tampilan konsisten di semua halaman ---------- */

    public function test_custom_request_dan_peta_tampil_di_ringkasan_cek_pesanan_akun_dan_admin(): void
    {
        $l = $this->layanan();
        $pel = $this->pelanggan();
        $this->kirim($pel, $this->data($l))->assertSessionHasNoErrors();
        $p = Pemesanan::with('klien')->firstOrFail();
        $petaLokasi = e($p->petaUrl());
        $petaAlamat = e($p->klien->petaUrl());

        $halaman = [
            'ringkasan' => $this->actingAs($pel, 'pelanggan')->get(URL::signedRoute('pemesanan.ringkasan', ['pemesanan' => $p->kode])),
            'status' => $this->get('/cek-pesanan/' . $p->kode),
            'akun' => $this->get('/akun'),
            'admin' => $this->actingAs($this->admin(), 'web')->get(route('admin.pemesanan.show', $p)),
        ];

        foreach ($halaman as $nama => $res) {
            $res->assertOk();
            $res->assertSee('Custom request', false);
            $res->assertSee('Dekor warna emas', false);
            $res->assertSee($petaLokasi, false);
            $res->assertSee($petaAlamat, false);
            $res->assertSee('Lihat di peta', false);
            $res->assertSee('Dekat alun-alun', false);
            $res->assertSee('Jl. Mawar No. 1, Indramayu', false);
            $res->assertDontSee($nama === 'admin' ? 'Catatan (pesanan lama)' : 'Catatan', false);   // admin punya label "Catatan" lain di modal pembayaran                                  // tidak ada catatan umum pada pesanan baru
        }
    }

    public function test_pesanan_tanpa_titik_tidak_menampilkan_tautan_peta(): void
    {
        $l = $this->layanan();
        $pel = $this->pelanggan();
        $this->kirim($pel, $this->data($l, ['alamat_lat' => '', 'alamat_lng' => '', 'lokasi_lat' => '', 'lokasi_lng' => '']));
        $p = Pemesanan::firstOrFail();

        $this->get(URL::signedRoute('pemesanan.ringkasan', ['pemesanan' => $p->kode]))->assertOk()->assertDontSee('Lihat di peta');
        $this->get('/cek-pesanan/' . $p->kode)->assertOk()->assertDontSee('Lihat di peta');
        $this->get('/akun')->assertOk()->assertDontSee('Lihat di peta');
    }

    public function test_catatan_umum_pesanan_lama_masih_tampil_di_admin(): void
    {
        $k = Klien::create(['nama' => 'Klien Lama', 'no_hp' => '0813-0000-1111']);
        $p = Pemesanan::create([
            'kode' => 'IKG-2025-001', 'klien_id' => $k->id, 'tanggal_acara' => $this->hari(45),
            'lokasi_acara' => 'Gedung Lama', 'total_biaya' => 1000, 'catatan' => 'Catatan dari pesanan lama',
        ]);

        $this->actingAs($this->admin(), 'web')->get(route('admin.pemesanan.show', $p))->assertOk()
            ->assertSee('Catatan (pesanan lama)')->assertSee('Catatan dari pesanan lama');
    }

    public function test_admin_mengubah_rincian_tanpa_menghapus_custom_request(): void
    {
        $l = $this->layanan();
        $this->kirim($this->pelanggan(), $this->data($l))->assertSessionHasNoErrors();
        $p = Pemesanan::firstOrFail();
        $d = DetailPemesanan::firstOrFail();

        $this->actingAs($this->admin(), 'web')->put(route('admin.pemesanan.rincian', $p), [
            'item' => [$d->id => ['jumlah' => 1, 'harga_satuan' => 30_000_000]],
            'diskon' => 0, 'alasan_rincian' => 'Koreksi harga paket',
        ])->assertSessionHasNoErrors();

        $d->refresh();
        $this->assertSame(30_000_000, (int) $d->harga_satuan);
        $this->assertSame('Dekor warna emas', $d->custom_request);
    }

    /* ---------- Custom request per layanan: penyimpanan dan tampilan ---------- */

    public function test_custom_request_tersimpan_terpisah_untuk_setiap_layanan(): void
    {
        $wedding = $this->layanan();
        $catering = $this->layanan('Prasmanan', 'Catering', 75_000);

        $this->kirim($this->pelanggan(), $this->data($wedding, ['items' => [
            ['layanan_id' => $wedding->id, 'jumlah' => 1, 'custom_request' => 'Dekor dominan emas'],
            ['layanan_id' => $catering->id, 'jumlah' => 100, 'custom_request' => 'Tanpa pedas dan tanpa kacang'],
        ]]))->assertSessionHasNoErrors();

        $p = Pemesanan::with('detail')->firstOrFail();
        $this->assertCount(2, $p->detail);
        $this->assertSame('Dekor dominan emas', $p->detail->firstWhere('layanan_id', $wedding->id)->custom_request);
        $this->assertSame('Tanpa pedas dan tanpa kacang', $p->detail->firstWhere('layanan_id', $catering->id)->custom_request);
    }

    public function test_custom_request_baris_layanan_sama_digabung_tanpa_duplikat(): void
    {
        $c = $this->layanan('Nasi Box', 'Catering', 30_000);

        $this->kirim($this->pelanggan(), $this->data($c, ['items' => [
            ['layanan_id' => $c->id, 'jumlah' => 50, 'custom_request' => 'Tanpa pedas'],
            ['layanan_id' => $c->id, 'jumlah' => 50, 'custom_request' => 'Tanpa pedas'],
            ['layanan_id' => $c->id, 'jumlah' => 20, 'custom_request' => 'Tanpa kacang'],
        ]]))->assertSessionHasNoErrors();

        $d = DetailPemesanan::firstOrFail();
        $this->assertDatabaseCount('detail_pemesanan', 1);
        $this->assertSame(120, (int) $d->jumlah);
        $this->assertSame("Tanpa pedas\nTanpa kacang", $d->custom_request);
    }

    public function test_custom_request_kosong_disimpan_sebagai_null(): void
    {
        $l = $this->layanan();

        $this->kirim($this->pelanggan(), $this->data($l, ['items' => [
            ['layanan_id' => $l->id, 'jumlah' => 1, 'custom_request' => ''],
        ]]))->assertSessionHasNoErrors();

        $this->assertNull(DetailPemesanan::firstOrFail()->custom_request);
    }

    public function test_custom_request_lebih_dari_seribu_karakter_ditolak_dan_pesannya_tampil(): void
    {
        $l = $this->layanan();
        $pel = $this->pelanggan();

        $this->actingAs($pel, 'pelanggan')->from('/pemesanan')->post('/pemesanan', $this->data($l, ['items' => [
            4 => ['layanan_id' => $l->id, 'jumlah' => 1, 'custom_request' => str_repeat('a', 1001)],
        ]]))->assertRedirect('/pemesanan');                                    // bukan assertSessionHasErrors(): lihat catatan di test koordinat
        $this->assertDatabaseCount('pemesanan', 0);

        $this->get('/pemesanan')->assertOk()->assertSee('Custom request maksimal 1000 karakter per layanan.');
    }

    public function test_field_catatan_umum_diabaikan_pada_pemesanan_baru(): void
    {
        $l = $this->layanan();

        $this->kirim($this->pelanggan(), $this->data($l, ['catatan' => 'Catatan umum lama']))->assertSessionHasNoErrors();

        $this->assertNull(Pemesanan::firstOrFail()->catatan);
    }

    public function test_custom_request_tiap_layanan_tampil_di_bawah_layanannya_pada_semua_halaman(): void
    {
        $wedding = $this->layanan();
        $catering = $this->layanan('Prasmanan', 'Catering', 75_000);
        $pel = $this->pelanggan();
        $this->kirim($pel, $this->data($wedding, ['items' => [
            ['layanan_id' => $wedding->id, 'jumlah' => 1, 'custom_request' => 'Dekor dominan emas'],
            ['layanan_id' => $catering->id, 'jumlah' => 100, 'custom_request' => 'Tanpa pedas'],
        ]]))->assertSessionHasNoErrors();
        $p = Pemesanan::firstOrFail();

        $halaman = [
            'ringkasan' => $this->actingAs($pel, 'pelanggan')->get(URL::signedRoute('pemesanan.ringkasan', ['pemesanan' => $p->kode])),
            'status' => $this->get('/cek-pesanan/' . $p->kode),
            'akun' => $this->get('/akun'),
            'admin' => $this->actingAs($this->admin(), 'web')->get(route('admin.pemesanan.show', $p)),
        ];

        foreach ($halaman as $res) {
            $res->assertOk()->assertSeeInOrder(['Wedding Lengkap', 'Dekor dominan emas', 'Prasmanan', 'Tanpa pedas'], false);
        }
    }

    public function test_custom_request_di_escape_pada_semua_halaman(): void
    {
        $l = $this->layanan();
        $pel = $this->pelanggan();
        $this->kirim($pel, $this->data($l, ['items' => [
            ['layanan_id' => $l->id, 'jumlah' => 1, 'custom_request' => '<script>alert(1)</script>'],
        ]]))->assertSessionHasNoErrors();
        $p = Pemesanan::firstOrFail();

        $halaman = [
            'ringkasan' => $this->actingAs($pel, 'pelanggan')->get(URL::signedRoute('pemesanan.ringkasan', ['pemesanan' => $p->kode])),
            'status' => $this->get('/cek-pesanan/' . $p->kode),
            'akun' => $this->get('/akun'),
            'admin' => $this->actingAs($this->admin(), 'web')->get(route('admin.pemesanan.show', $p)),
        ];

        foreach ($halaman as $res) {
            $res->assertOk()
                ->assertDontSee('<script>alert(1)</script>', false)
                ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        }
    }
}