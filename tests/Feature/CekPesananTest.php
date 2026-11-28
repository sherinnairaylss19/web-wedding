<?php

namespace Tests\Feature;

use App\Models\{Klien, Layanan, Pelanggan, Pemesanan};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Cek Pesanan adalah area pelanggan: wajib login (guard 'pelanggan') dan hanya pesanan dengan pelanggan_id yang sama
 * dengan akun yang login. Halaman ini hanya menampilkan data; perubahan pesanan dikonsultasikan lewat WhatsApp.
 */
class CekPesananTest extends TestCase
{
    use RefreshDatabase;

    private const PESAN_TIDAK_DITEMUKAN = 'Kode pemesanan tidak ditemukan di akun Anda. Periksa kembali kodenya.';

    private int $akun = 0;
    private int $urut = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null]);
    }

    private function pelanggan(): Pelanggan
    {
        $this->akun++;

        return Pelanggan::create([
            'nama' => 'Rina ' . $this->akun, 'email' => "rina{$this->akun}@ikes.test",
            'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ]);
    }

    private function layanan(): Layanan
    {
        return Layanan::create(['nama' => 'Wedding Lengkap', 'kategori' => 'Wedding', 'deskripsi' => 'Paket uji', 'harga' => 35_000_000]);
    }

    /** Pesanan langsung lewat model. $pel null = pesanan lama tanpa akun (pelanggan_id kosong). */
    private function pesanan(?Pelanggan $pel, array $o = []): Pemesanan
    {
        $this->urut++;
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        return Pemesanan::create(array_merge([
            'kode' => sprintf('IKG-2026-%03d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel?->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji', 'total_biaya' => 35_000_000,
        ], $o));
    }

    private function denganLayanan(Pemesanan $p, ?string $request = null): Pemesanan
    {
        $l = $this->layanan();
        $p->detail()->create([
            'layanan_id' => $l->id, 'jumlah' => 1, 'harga_satuan' => 35_000_000, 'subtotal' => 35_000_000, 'custom_request' => $request,
        ]);

        return $p;
    }

    /** Teks pesan dari tautan wa.me (sudah di-decode). */
    private function teksWa(string $url): string
    {
        return urldecode(Str::after($url, '?text='));
    }

    /* ---------- Wajib login + tujuan kembali ---------- */

    public function test_tamu_diarahkan_ke_login_dengan_tujuan_kembali(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $info = 'Silakan login untuk melihat pesanan Anda.';

        $this->get('/cek-pesanan')->assertRedirect(route('pelanggan.login'))
            ->assertSessionHas('pelanggan.intended', route('pemesanan.cek'))->assertSessionHas('info', $info);

        $this->get('/cek-pesanan/' . $p->kode)->assertRedirect(route('pelanggan.login'))
            ->assertSessionHas('pelanggan.intended', route('pemesanan.status', $p));

        // Kode yang tidak ada diperlakukan sama: tamu tidak bisa membedakan kode yang ada dan tidak ada.
        $this->get('/cek-pesanan/IKG-2000-999')->assertRedirect(route('pelanggan.login'));

        $this->post('/cek-pesanan', ['kode' => $p->kode])->assertRedirect(route('pelanggan.login'))
            ->assertSessionHas('pelanggan.intended', route('pemesanan.cek'));
    }

    public function test_login_dari_halaman_status_kembali_ke_halaman_status(): void
    {
        $pel = $this->pelanggan();
        $p = $this->denganLayanan($this->pesanan($pel));
        $url = route('pemesanan.status', $p);

        $this->get($url)->assertRedirect(route('pelanggan.login'));
        $this->post('/masuk', ['email' => $pel->email, 'password' => 'rahasia123'])->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee($p->kode);
    }

    public function test_menu_cek_pesanan_di_navigasi_mengarah_ke_area_login_untuk_tamu(): void
    {
        $this->get('/katalog')->assertOk()->assertSee(route('pemesanan.cek'), false);
        $this->get(route('pemesanan.cek'))->assertRedirect(route('pelanggan.login'));
    }

    /* ---------- Otorisasi kepemilikan ---------- */

    public function test_daftar_hanya_menampilkan_pesanan_milik_akun(): void
    {
        $a = $this->pelanggan();
        $b = $this->pelanggan();
        $a1 = $this->denganLayanan($this->pesanan($a));
        $a2 = $this->denganLayanan($this->pesanan($a));
        $milikB = $this->pesanan($b);
        $lama = $this->pesanan(null);   // pesanan lama tanpa akun

        $this->actingAs($a, 'pelanggan')->get('/cek-pesanan')->assertOk()
            ->assertSee('Pesanan Anda')
            ->assertSee($a1->kode)->assertSee($a2->kode)
            ->assertDontSee($milikB->kode)->assertDontSee($lama->kode);
    }

    public function test_daftar_kosong_untuk_akun_tanpa_pesanan(): void
    {
        $this->pesanan($this->pelanggan());

        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/cek-pesanan')->assertOk()
            ->assertSee('Belum ada pesanan di akun ini');
    }

    public function test_cari_kode_milik_sendiri_menuju_halaman_status(): void
    {
        $a = $this->pelanggan();
        $p = $this->pesanan($a);

        // Huruf kecil dan spasi di sekitar kode tetap dikenali.
        $this->actingAs($a, 'pelanggan')->post('/cek-pesanan', ['kode' => '  ' . strtolower($p->kode) . ' '])
            ->assertRedirect(route('pemesanan.status', $p))->assertSessionHasNoErrors();
    }

    public function test_cari_kode_orang_lain_pesanan_lama_atau_tidak_ada_mendapat_pesan_yang_sama(): void
    {
        $a = $this->pelanggan();
        $milikB = $this->pesanan($this->pelanggan());
        $lama = $this->pesanan(null);

        foreach ([$milikB->kode, $lama->kode, 'IKG-2000-999'] as $kode) {
            $this->actingAs($a, 'pelanggan')->post('/cek-pesanan', ['kode' => $kode])
                ->assertSessionHasErrors(['kode' => self::PESAN_TIDAK_DITEMUKAN]);
        }
    }

    public function test_status_hanya_untuk_pemilik(): void
    {
        $a = $this->pelanggan();
        $b = $this->pelanggan();
        $p = $this->denganLayanan($this->pesanan($a));
        $lama = $this->pesanan(null);

        $this->actingAs($a, 'pelanggan')->get('/cek-pesanan/' . $p->kode)->assertOk()->assertSee($p->kode);

        // Akun lain, pesanan lama tanpa akun, dan kode yang tidak ada: semuanya 403 yang sama (tidak bisa ditebak lewat 404).
        $this->actingAs($b, 'pelanggan')->get('/cek-pesanan/' . $p->kode)->assertForbidden();
        $this->actingAs($a, 'pelanggan')->get('/cek-pesanan/' . $lama->kode)->assertForbidden();
        $this->actingAs($a, 'pelanggan')->get('/cek-pesanan/IKG-2000-999')->assertForbidden();
    }

    public function test_status_tidak_bisa_dibuka_lewat_huruf_kecil_milik_orang_lain(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/cek-pesanan/' . strtolower($p->kode))->assertForbidden();
    }

    /* ---------- Informasi pesanan ---------- */

    public function test_status_menampilkan_rincian_layanan_status_dan_peta(): void
    {
        $a = $this->pelanggan();
        $p = $this->denganLayanan($this->pesanan($a, [
            'status_pemesanan' => 'Dikonfirmasi', 'lokasi_detail' => 'Dekat alun-alun',
            'lokasi_lat' => -6.3267, 'lokasi_lng' => 108.3200,
        ]), 'Dekor warna emas');
        $peta = Pemesanan::find($p->id)->petaUrl();
        $this->assertNotNull($peta);

        $this->actingAs($a, 'pelanggan')->get('/cek-pesanan/' . $p->kode)->assertOk()
            ->assertSee('Ayu Pratiwi')
            ->assertSee('Wedding Lengkap')->assertSee('Dekor warna emas')
            ->assertSee('Dikonfirmasi')->assertSee('Belum Bayar')
            ->assertSee(tgl_long($p->tanggal_acara))
            ->assertSee('Gedung Uji')->assertSee('Dekat alun-alun')
            ->assertSee('Lihat di peta')->assertSee(e($peta), false)
            ->assertSee(rupiah(35_000_000));
    }

    public function test_status_tanpa_koordinat_tidak_menampilkan_tautan_peta(): void
    {
        $a = $this->pelanggan();
        $p = $this->denganLayanan($this->pesanan($a));

        $this->actingAs($a, 'pelanggan')->get('/cek-pesanan/' . $p->kode)->assertOk()->assertDontSee('Lihat di peta');
    }

    public function test_status_menampilkan_pembayaran_dan_sisa_tagihan(): void
    {
        $a = $this->pelanggan();
        $p = $this->denganLayanan($this->pesanan($a, ['total_biaya' => 10_000_000]));
        $p->pembayaran()->create([
            'jenis_pembayaran' => 'DP', 'metode_bayar' => 'Transfer', 'nominal' => 4_000_000, 'tanggal_bayar' => today()->toDateString(),
        ]);
        $p->refreshPembayaran();

        $this->actingAs($a, 'pelanggan')->get('/cek-pesanan/' . $p->kode)->assertOk()
            ->assertSee('Riwayat Pembayaran')
            ->assertSee(rupiah(4_000_000))->assertSee(rupiah(6_000_000));
    }

    /* ---------- Tidak ada perubahan langsung ---------- */

    public function test_halaman_cek_pesanan_tidak_menerima_perubahan_langsung(): void
    {
        $a = $this->pelanggan();
        $p = $this->denganLayanan($this->pesanan($a));
        $url = '/cek-pesanan/' . $p->kode;
        $ubah = ['lokasi_acara' => 'Lokasi Baru', 'tanggal_acara' => now('Asia/Jakarta')->addDays(60)->toDateString(), 'total_biaya' => 1];

        $this->actingAs($a, 'pelanggan');
        $this->put($url, $ubah)->assertStatus(405);
        $this->patch($url, $ubah)->assertStatus(405);
        $this->post($url, $ubah)->assertStatus(405);
        $this->delete($url)->assertStatus(405);

        $this->assertSame('Gedung Uji', $p->fresh()->lokasi_acara);
        $this->assertSame(35_000_000, (int) $p->fresh()->total_biaya);
    }

    /* ---------- Konsultasi WhatsApp untuk perubahan ---------- */

    public function test_tautan_konsultasi_perubahan_memuat_kode_nama_dan_tanggal_acara(): void
    {
        $p = $this->denganLayanan($this->pesanan($this->pelanggan()));
        $url = $p->waUbahUrl('tanggal');

        $this->assertStringStartsWith('https://wa.me/' . config('ikes.wa_number') . '?text=', $url);
        $teks = $this->teksWa($url);
        $this->assertStringContainsString("*Kode Pesanan*: {$p->kode}", $teks);
        $this->assertStringContainsString('*Nama Pemesan*: Ayu Pratiwi', $teks);
        $this->assertStringContainsString('*Tanggal Acara*: ' . tgl_long($p->tanggal_acara), $teks);
        $this->assertStringContainsString('Ubah tanggal acara', $teks);
    }

    public function test_jenis_perubahan_tidak_dikenal_tidak_masuk_ke_pesan(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $teks = $this->teksWa($p->waUbahUrl('<script>alert(1)</script>'));

        $this->assertStringNotContainsString('<script>', $teks);
        $this->assertStringContainsString('(paket, jadwal, lokasi, atau rincian)', $teks);
        $this->assertSame($this->teksWa($p->waUbahUrl()), $teks);   // sama dengan tanpa jenis
    }

    public function test_pesanan_berjalan_menampilkan_tombol_konsultasi_untuk_setiap_jenis_perubahan(): void
    {
        $a = $this->pelanggan();
        $p = $this->denganLayanan($this->pesanan($a));

        $res = $this->actingAs($a, 'pelanggan')->get('/cek-pesanan/' . $p->kode)->assertOk()
            ->assertSee('Ingin Mengubah Pesanan?')
            ->assertSee($p->waTanyaUrl(), false)
            ->assertDontSee('tidak dapat diubah.');
        foreach (array_keys(Pemesanan::JENIS_PERUBAHAN) as $jenis) {
            $res->assertSee($p->waUbahUrl($jenis), false);
        }
    }

    public function test_pesanan_selesai_atau_dibatalkan_tidak_menawarkan_perubahan(): void
    {
        $a = $this->pelanggan();

        foreach (['Selesai', 'Dibatalkan'] as $status) {
            $p = $this->denganLayanan($this->pesanan($a, ['status_pemesanan' => $status]));

            $this->actingAs($a, 'pelanggan')->get('/cek-pesanan/' . $p->kode)->assertOk()
                ->assertSee('tidak dapat diubah')
                ->assertSee($p->waTanyaUrl(), false)
                ->assertDontSee($p->waUbahUrl('paket'), false);
        }
    }

    public function test_tautan_tanya_memuat_kode_nama_dan_tanggal_acara(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $teks = $this->teksWa($p->waTanyaUrl());

        $this->assertStringContainsString("*Kode Pesanan*: {$p->kode}", $teks);
        $this->assertStringContainsString('*Nama Pemesan*: Ayu Pratiwi', $teks);
        $this->assertStringContainsString('*Tanggal Acara*: ' . tgl_long($p->tanggal_acara), $teks);
    }

    /* ---------- Kepemilikan di model ---------- */

    public function test_milik_pelanggan_menolak_id_kosong_akun_lain_dan_pesanan_tanpa_akun(): void
    {
        $a = $this->pelanggan();
        $b = $this->pelanggan();
        $milikA = $this->pesanan($a);
        $lama = $this->pesanan(null);

        $this->assertTrue($milikA->milikPelanggan($a->id));
        $this->assertTrue($milikA->milikPelanggan((string) $a->id));
        $this->assertFalse($milikA->milikPelanggan($b->id));
        $this->assertFalse($milikA->milikPelanggan(null));
        $this->assertFalse($lama->milikPelanggan($a->id));
        $this->assertFalse($lama->milikPelanggan(null));
    }
}
