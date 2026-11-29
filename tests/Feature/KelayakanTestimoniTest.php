<?php

namespace Tests\Feature;

use App\Models\{Klien, Pelanggan, Pemesanan, Testimoni};
use App\Services\KelayakanTestimoniService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kelayakan testimoni: pesanan harus milik akun yang login, berstatus Selesai, dan belum punya testimoni.
 * Pesan untuk kode milik orang lain / pesanan lama / kode tidak ada / pesanan terhapus harus identik (tidak bisa ditebak).
 */
class KelayakanTestimoniTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;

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

    private function kirim(Pelanggan $pel, string $kode, array $o = [])
    {
        return $this->actingAs($pel, 'pelanggan')->post('/testimoni', array_merge([
            'kode' => $kode, 'rating' => 5, 'isi' => 'Pelayanannya sangat memuaskan dan rapi.',
        ], $o));
    }

    private function layanan(): KelayakanTestimoniService
    {
        return app(KelayakanTestimoniService::class);
    }

    /* ---------- Jalur berhasil ---------- */

    public function test_pemilik_pesanan_selesai_bisa_mengirim_testimoni_berstatus_menunggu(): void
    {
        $a = $this->pelanggan();
        $p = $this->pesanan($a);

        $this->kirim($a, $p->kode)->assertRedirect(route('testimoni'))->assertSessionHasNoErrors();

        $t = Testimoni::first();
        $this->assertSame($p->id, $t->pemesanan_id);
        $this->assertSame($a->id, $t->pelanggan_id);
        $this->assertSame('Menunggu', $t->status_tampil);
    }

    public function test_kode_huruf_kecil_dan_spasi_tetap_dikenali(): void
    {
        $a = $this->pelanggan();
        $p = $this->pesanan($a);

        $this->kirim($a, '  ' . strtolower($p->kode) . ' ')->assertSessionHasNoErrors();

        $this->assertSame(1, Testimoni::count());
    }

    /* ---------- Status pesanan ---------- */

    public function test_pesanan_belum_selesai_ditolak_dengan_status_pada_pesan(): void
    {
        $a = $this->pelanggan();

        foreach (['Menunggu Konfirmasi', 'Dikonfirmasi'] as $status) {
            $p = $this->pesanan($a, $status);

            $this->kirim($a, $p->kode)->assertSessionHasErrors(['kode' => 'Testimoni hanya dapat dikirim setelah pesanan berstatus Selesai. Status pesanan ini: ' . $status . '.']);
        }

        $this->assertSame(0, Testimoni::count());
    }

    public function test_pesanan_dibatalkan_ditolak(): void
    {
        $a = $this->pelanggan();
        $p = $this->pesanan($a, 'Dibatalkan');

        $this->kirim($a, $p->kode)->assertSessionHasErrors(['kode' => KelayakanTestimoniService::PESAN_DIBATALKAN]);
        $this->assertSame(0, Testimoni::count());
    }

    public function test_satu_pesanan_hanya_satu_testimoni(): void
    {
        $a = $this->pelanggan();
        $p = $this->pesanan($a);

        $this->kirim($a, $p->kode)->assertSessionHasNoErrors();
        $this->kirim($a, $p->kode)->assertSessionHasErrors(['kode' => KelayakanTestimoniService::PESAN_SUDAH_ADA]);

        $this->assertSame(1, Testimoni::count());
    }

    /* ---------- Kepemilikan ---------- */

    public function test_milik_orang_lain_pesanan_lama_kode_tidak_ada_dan_terhapus_mendapat_pesan_yang_sama(): void
    {
        $a = $this->pelanggan();
        $milikB = $this->pesanan($this->pelanggan());
        $lama = $this->pesanan(null);
        $terhapus = $this->pesanan($a);
        $terhapus->delete();

        foreach ([$milikB->kode, $lama->kode, 'IKG-2000-999', $terhapus->kode] as $kode) {
            $this->kirim($a, $kode)->assertSessionHasErrors(['kode' => KelayakanTestimoniService::PESAN_TIDAK_DITEMUKAN]);
        }

        $this->assertSame(0, Testimoni::count());
    }

    public function test_tamu_diarahkan_ke_login_dan_tidak_menyimpan_testimoni(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $this->post('/testimoni', ['kode' => $p->kode, 'rating' => 5, 'isi' => 'Pelayanannya sangat memuaskan.'])
            ->assertRedirect(route('pelanggan.login'));

        $this->assertSame(0, Testimoni::count());
    }

    /* ---------- Service ---------- */

    public function test_service_kendala_dan_layak(): void
    {
        $a = $this->pelanggan();
        $b = $this->pelanggan();
        $selesai = $this->pesanan($a);

        $this->assertNull($this->layanan()->kendala($selesai, $a->id));
        $this->assertTrue($this->layanan()->layak($selesai, (string) $a->id));
        $this->assertFalse($this->layanan()->layak($selesai, $b->id));
        $this->assertFalse($this->layanan()->layak($selesai, null));
        $this->assertFalse($this->layanan()->layak(null, $a->id));
        $this->assertNull($this->layanan()->cariPesananMilik(null, $selesai->kode));
        $this->assertNull($this->layanan()->cariPesananMilik($b->id, $selesai->kode));
        $this->assertTrue($selesai->is($this->layanan()->cariPesananMilik($a->id, strtolower($selesai->kode))));
    }

    public function test_pesanan_layak_hanya_selesai_milik_akun_dan_belum_ditulis(): void
    {
        $a = $this->pelanggan();
        $layak = $this->pesanan($a);
        $sudahDitulis = $this->pesanan($a);
        $sudahDitulis->testimoni()->create(['pelanggan_id' => $a->id, 'rating' => 5, 'isi' => 'Sudah ditulis sebelumnya.']);
        $this->pesanan($a, 'Dikonfirmasi');
        $this->pesanan($a, 'Dibatalkan');
        $this->pesanan($this->pelanggan());   // milik akun lain
        $this->pesanan(null);                 // pesanan lama

        $hasil = $this->layanan()->pesananLayak($a);

        $this->assertCount(1, $hasil);
        $this->assertTrue($layak->is($hasil->first()));
    }

    /* ---------- Model & data lama ---------- */

    public function test_model_menolak_testimoni_dari_akun_yang_bukan_pemilik(): void
    {
        $a = $this->pelanggan();
        $b = $this->pelanggan();
        $p = $this->pesanan($a);

        $this->expectException(\DomainException::class);
        $p->testimoni()->create(['pelanggan_id' => $b->id, 'rating' => 5, 'isi' => 'Bukan pemilik pesanan.']);
    }

    public function test_data_lama_tanpa_akun_tetap_bisa_dibuat_dan_tampil_di_publik(): void
    {
        $lama = $this->pesanan(null);
        $lama->testimoni()->create(['rating' => 4, 'isi' => 'Testimoni lama tanpa akun tetap tampil.', 'status_tampil' => 'Tampil']);

        $this->assertNull(Testimoni::first()->pelanggan_id);
        $this->get('/testimoni')->assertOk()->assertSee('Testimoni lama tanpa akun tetap tampil.');
    }
}
