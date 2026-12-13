<?php

namespace Tests\Feature;

use App\Models\Layanan;
use App\Models\Pelanggan;
use App\Models\Pemesanan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KalkulasiHargaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null]);
        $this->actingAs(Pelanggan::create([
            'nama' => 'Ayu', 'email' => 'ayu@ikes.test', 'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ]), 'pelanggan');
    }

    private function layanan(array $o = []): Layanan
    {
        return Layanan::create(array_merge([
            'nama' => 'Prasmanan', 'kategori' => 'Catering', 'deskripsi' => 'Paket uji', 'harga' => 75000,
            'benefit' => ['Nasi', 'Ayam', 'Buah'],
        ], $o));
    }

    private function hitung(Layanan $l, array $item = [])
    {
        return $this->postJson('/pemesanan/kalkulasi', ['items' => [['layanan_id' => $l->id, 'jumlah' => 100] + $item]]);
    }

    public function test_harga_dari_database_dan_kiriman_harga_diabaikan(): void
    {
        $this->hitung($this->layanan(), ['harga_satuan' => 1, 'subtotal' => 1])->assertOk()
            ->assertJsonPath('total', 7500000)->assertJsonPath('items.0.custom_benefits', null)->assertJsonPath('perlu_penawaran', false);
        $this->assertDatabaseCount('pemesanan', 0);
    }

    public function test_perubahan_benefit_dibersihkan_dan_ditandai_perlu_penawaran(): void
    {
        $this->hitung($this->layanan(), ['custom_benefits' => ['Nasi', '  ', null, 'Es  Buah', 'es buah']])->assertOk()
            ->assertJsonPath('items.0.custom_benefits', ['Nasi', 'Es Buah'])
            ->assertJsonPath('items.0.rincian_harga.dihapus', ['Ayam', 'Buah'])
            ->assertJsonPath('total', 7500000)->assertJsonPath('perlu_penawaran', true);
    }

    public function test_semua_benefit_dihapus_tetap_tercatat(): void
    {
        $this->hitung($this->layanan(), ['custom_benefits' => ['']])->assertOk()
            ->assertJsonPath('items.0.custom_benefits', [])->assertJsonPath('total', 7500000)
            ->assertJsonPath('perlu_penawaran', false);   // tidak ada item di luar katalog
    }

    public function test_batas_jumlah_dan_panjang_poin(): void
    {
        $l = $this->layanan();
        $poin = fn (int $n) => array_map(fn ($i) => "Poin $i", range(1, $n));

        $this->hitung($l, ['custom_benefits' => $poin(20)])->assertOk();
        $this->hitung($l, ['custom_benefits' => [...$poin(20), '', 'poin 1']])->assertOk();   // kosong & duplikat tidak dihitung
        $this->hitung($l, ['custom_benefits' => $poin(21)])->assertJsonValidationErrors('items.0.custom_benefits');
        $this->hitung($l, ['custom_benefits' => [str_repeat('a', 151)]])->assertJsonValidationErrors('items.0.custom_benefits');
        $this->hitung($l, ['custom_benefits' => [['x']]])->assertJsonValidationErrors('items.0.custom_benefits');
    }

    public function test_wedding_selalu_satu(): void
    {
        $this->hitung($this->layanan(['kategori' => 'Wedding', 'harga' => 35000000]))->assertOk()
            ->assertJsonPath('items.0.jumlah', 1)->assertJsonPath('total', 35000000);
    }

    public function test_form_memuat_kotak_benefit_dan_konfigurasi_pratinjau(): void
    {
        $l = $this->layanan();

        $this->get('/pemesanan?layanan=' . $l->id)->assertOk()
            ->assertSee('Benefit Layanan')
            ->assertSee('name="items[0][custom_benefits][]"', false)
            ->assertSee('name="items[__I__][custom_benefits][]"', false)
            ->assertSee('window.IKES_PEMESANAN', false)
            ->assertSee('js/pemesanan-layanan.js', false);
    }

    public function test_pratinjau_tidak_menghabiskan_jatah_throttle_penyimpanan(): void
    {
        $l = $this->layanan();
        foreach (range(1, 15) as $n) {
            $this->hitung($l)->assertOk();
        }

        // Hanya penanda benefit kosong yang terkirim = klien menghapus semua poin.
        $this->post('/pemesanan', [
            'nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-7890', 'lokasi_acara' => 'Gedung Uji',
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(),
            'items' => [['layanan_id' => $l->id, 'jumlah' => 100, 'custom_benefits' => ['']]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([], Pemesanan::firstOrFail()->detail->first()->custom_benefits);
    }

    public function test_pemesanan_menyimpan_custom_benefits_dan_rincian(): void
    {
        $l = $this->layanan();
        $this->post('/pemesanan', [
            'nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-7890', 'lokasi_acara' => 'Gedung Uji',
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(),
            'items' => [['layanan_id' => $l->id, 'jumlah' => 100, 'custom_benefits' => ['Nasi', 'Ayam', 'Buah', 'Puding']]],
        ])->assertSessionHasNoErrors();

        $p = Pemesanan::firstOrFail();
        $d = $p->detail->first();
        $this->assertSame(['Nasi', 'Ayam', 'Buah', 'Puding'], $d->custom_benefits);
        $this->assertSame(75000, $d->rincian_harga['harga_katalog']);
        $this->assertSame(['Puding'], $d->rincian_harga['ditambah']);
        $this->assertStringContainsString('Tambah benefit: Puding', $p->daftarLayananTeks());
    }
}
