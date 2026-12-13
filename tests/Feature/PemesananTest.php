<?php

namespace Tests\Feature;

use App\Models\Layanan;
use App\Models\Pelanggan;
use App\Models\Pemesanan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PemesananTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Notifikasi Fonnte opsional; matikan agar test tidak pernah memanggil API sungguhan (token bisa terisi dari .env).
        config(['ikes.fonnte_token' => null]);
    }

    private function layanan(array $o = []): Layanan
    {
        return Layanan::create(array_merge([
            'nama' => 'Wedding Lengkap', 'kategori' => 'Wedding', 'deskripsi' => 'Paket uji', 'harga' => 35000000,
        ], $o));
    }

    /** Akun pelanggan dengan email unik. Pemesanan wajib login, dan satu akun hanya boleh punya satu pemesanan aktif. */
    private function pelanggan(): Pelanggan
    {
        $this->akun++;

        return Pelanggan::create([
            'nama' => 'Pelanggan ' . $this->akun, 'email' => "pelanggan{$this->akun}@ikes.test",
            'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ]);
    }

    /** Kirim form pemesanan sebagai pelanggan. Tanpa $pel, tiap kiriman memakai akun baru agar tidak terkena batas 1 akun = 1 pesanan aktif. */
    private function kirim(array $data, ?Pelanggan $pel = null)
    {
        return $this->actingAs($pel ?? $this->pelanggan(), 'pelanggan')->post('/pemesanan', $data);
    }

    /** Payload form pemesanan: satu baris layanan (items[0]). */
    private function data(Layanan $l, int $jumlah = 1, array $o = []): array
    {
        return array_merge([
            'nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-7890',
            'items' => [['layanan_id' => $l->id, 'jumlah' => $jumlah]],
            // Harus di dalam jendela H-30..H-90 (WIB); 45 hari aman dari batas dan dari panjang bulan.
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(),
            'lokasi_acara' => 'Gedung Serbaguna Indramayu',
        ], $o);
    }

    private function ringkasanUrl(Pemesanan $p): string
    {
        return URL::signedRoute('pemesanan.ringkasan', ['pemesanan' => $p->kode]);
    }

    public function test_katalog_hanya_menampilkan_layanan_aktif(): void
    {
        $this->layanan(['nama' => 'Paket Dari DB']);
        $this->layanan(['nama' => 'Paket Nonaktif', 'aktif' => false]);

        $this->get('/katalog')->assertOk()->assertSee('Paket Dari DB')->assertDontSee('Paket Nonaktif');
        $this->get('/ikes_gallery')->assertRedirect('/');
    }

    public function test_pemesanan_valid_tersimpan_dan_menampilkan_ringkasan(): void
    {
        $l = $this->layanan();
        $pel = $this->pelanggan();
        $res = $this->kirim($this->data($l), $pel);

        $p = Pemesanan::with('klien', 'detail')->firstOrFail();
        $res->assertRedirect($this->ringkasanUrl($p));
        $this->assertEquals($pel->id, $p->pelanggan_id);
        $this->assertMatchesRegularExpression('/^IKG-' . now()->year . '-\d{3}$/', $p->kode);
        $this->assertSame('Menunggu Konfirmasi', $p->status_pemesanan);
        $this->assertSame('Belum Bayar', $p->status_pembayaran);
        $this->assertSame('Ayu Pratiwi', $p->klien->nama);
        $this->assertSame(35000000, (int) $p->total_biaya);
        $this->assertSame(35000000, (int) $p->detail->first()->harga_satuan);

        $this->get($this->ringkasanUrl($p))->assertOk()
            ->assertSee($p->kode)->assertSee('Ayu Pratiwi')->assertSee('Wedding Lengkap')->assertSee('Gedung Serbaguna Indramayu')
            ->assertSee('wa.me/', false);
    }

    public function test_kode_pemesanan_berurutan_dalam_satu_tahun(): void
    {
        $l = $this->layanan();
        $this->kirim($this->data($l));
        $this->kirim($this->data($l));

        $this->assertSame(
            [sprintf('IKG-%d-001', now()->year), sprintf('IKG-%d-002', now()->year)],
            Pemesanan::orderBy('id')->pluck('kode')->all()
        );
    }

    public function test_catering_menghitung_total_dari_jumlah_dan_wedding_selalu_satu(): void
    {
        $c = $this->layanan(['nama' => 'Prasmanan', 'kategori' => 'Catering', 'harga' => 75000, 'satuan' => '/ porsi']);
        $this->kirim($this->data($c, 200));
        $this->assertSame(15000000, (int) Pemesanan::latest('id')->first()->total_biaya);

        $w = $this->layanan();
        $this->kirim($this->data($w, 9));
        $this->assertSame(35000000, (int) Pemesanan::latest('id')->first()->total_biaya);
    }

    public function test_baris_layanan_yang_sama_ditolak_dan_beberapa_layanan_dijumlahkan(): void
    {
        $nasi = $this->layanan(['nama' => 'Nasi Box', 'kategori' => 'Catering', 'harga' => 30000]);
        $wedding = $this->layanan();

        $this->kirim($this->data($nasi, 1, ['items' => [
            ['layanan_id' => $nasi->id, 'jumlah' => 50],
            ['layanan_id' => $nasi->id, 'jumlah' => 50],
        ]]))->assertSessionHasErrors(['items.0.layanan_id', 'items.1.layanan_id']);
        $this->assertDatabaseCount('pemesanan', 0);

        $this->kirim($this->data($nasi, 1, ['items' => [
            ['layanan_id' => $nasi->id, 'jumlah' => 100],
            ['layanan_id' => $wedding->id, 'jumlah' => 1],
        ]]));

        $p = Pemesanan::with('detail')->firstOrFail();
        $this->assertCount(2, $p->detail);
        $this->assertSame(100, (int) $p->detail->firstWhere('layanan_id', $nasi->id)->jumlah);
        $this->assertSame(3000000 + 35000000, (int) $p->total_biaya);
    }

    public function test_klien_dengan_nomor_sama_tidak_dibuat_ganda(): void
    {
        $l = $this->layanan();
        $this->kirim($this->data($l));
        $this->kirim($this->data($l, 1, ['no_hp' => '+62 812 3456 7890']));   // format berbeda, nomor sama
        $this->kirim($this->data($l, 1, ['no_hp' => '081234567890']));
        $this->assertDatabaseCount('klien', 1);
        $this->assertDatabaseCount('pemesanan', 3);

        // Tanggal lain: tiga pemesanan di atas sudah memenuhi kuota 3 per tanggal.
        $this->kirim($this->data($l, 1, ['no_hp' => '0813-9999-0000', 'tanggal_acara' => now('Asia/Jakarta')->addDays(46)->toDateString()]));       // nomor lain = klien baru
        $this->assertDatabaseCount('klien', 2);
    }

    public function test_data_tidak_valid_kembali_ke_form_dan_tidak_disimpan(): void
    {
        $this->actingAs($this->pelanggan(), 'pelanggan')->from('/pemesanan')->post('/pemesanan', [
            'nama' => 'A', 'no_hp' => '123', 'items' => [['layanan_id' => 9999, 'jumlah' => 1]], 'tanggal_acara' => '2020-01-01',
        ])->assertRedirect('/pemesanan')
          ->assertSessionHasErrors(['nama', 'no_hp', 'items.0.layanan_id', 'tanggal_acara', 'lokasi_acara']);

        $this->assertDatabaseCount('pemesanan', 0);
        $this->assertDatabaseCount('klien', 0);
    }

    public function test_layanan_nonaktif_tidak_bisa_dipesan(): void
    {
        $l = $this->layanan(['aktif' => false]);
        $this->kirim($this->data($l))->assertSessionHasErrors('items.0.layanan_id');
        $this->assertDatabaseCount('pemesanan', 0);
    }

    public function test_ringkasan_butuh_tautan_bertanda_tangan(): void
    {
        $l = $this->layanan();
        $pel = $this->pelanggan();
        $this->kirim($this->data($l), $pel);
        $p = Pemesanan::firstOrFail();

        $this->get('/pemesanan/' . $p->kode)->assertForbidden();   // menebak kode saja tidak cukup, walau sudah login
        $this->get(URL::signedRoute('pemesanan.ringkasan', ['pemesanan' => 'IKG-2000-999']))->assertNotFound();
    }

    public function test_pesanan_baru_langsung_bisa_dilacak_pemiliknya_di_cek_pesanan(): void
    {
        // Cek Pesanan kini area pelanggan (login + kepemilikan); skenario lengkapnya ada di CekPesananTest.
        $pel = $this->pelanggan();
        $this->kirim($this->data($this->layanan()), $pel);
        $p = Pemesanan::firstOrFail();

        $this->get('/cek-pesanan')->assertOk()->assertSee($p->kode);
        $this->get('/cek-pesanan/' . $p->kode)->assertOk()->assertSee($p->kode);
    }

    public function test_owner_dinotifikasi_lewat_fonnte_bila_token_diisi(): void
    {
        config(['ikes.fonnte_token' => 'token-uji']);
        Http::fake();

        $this->kirim($this->data($this->layanan()));

        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.fonnte.com/send') && str_contains($r['message'], 'Ayu Pratiwi'));
        $this->assertDatabaseCount('pemesanan', 1);
    }

    public function test_kegagalan_fonnte_tidak_menggagalkan_pemesanan(): void
    {
        config(['ikes.fonnte_token' => 'token-uji']);
        Http::fake(fn () => throw new \RuntimeException('jaringan putus'));

        $this->kirim($this->data($this->layanan()))->assertRedirect();
        $this->assertDatabaseCount('pemesanan', 1);
    }
}
