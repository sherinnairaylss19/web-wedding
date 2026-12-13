<?php

namespace Tests\Feature;

use App\Models\{Admin, ItemTambahan, Layanan, Pelanggan, Pemesanan};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Harga otomatis dari benefit bawaan berharga dan add-on katalog. */
class HargaOtomatisBenefitTest extends TestCase
{
    use RefreshDatabase;

    private Layanan $l;
    private ItemTambahan $puding;
    private ItemTambahan $sate;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false, 'ikes.dp_persen' => 50]);
        $this->actingAs(Pelanggan::create(['nama' => 'Ayu', 'email' => 'ayu@ikes.test', 'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123')]), 'pelanggan');

        $this->l = Layanan::create(['nama' => 'Prasmanan', 'kategori' => 'Catering', 'deskripsi' => 'Paket uji', 'harga' => 75000, 'benefit' => [
            'Nasi',
            ['nama' => 'Buah', 'harga' => 5000, 'satuan' => 'per_porsi'],
            ['nama' => 'Chafing dish', 'harga' => 200000, 'satuan' => 'tetap'],
        ]]);
        $this->puding = ItemTambahan::create(['nama' => 'Puding', 'harga' => 4000, 'satuan' => 'per_porsi', 'kategori' => 'Catering']);
        $this->sate = ItemTambahan::create(['nama' => 'Live station sate', 'harga' => 2500000, 'satuan' => 'tetap']);
    }

    private function hitung(array $benefit, int $jumlah = 100)
    {
        return $this->postJson('/pemesanan/kalkulasi', ['items' => [['layanan_id' => $this->l->id, 'jumlah' => $jumlah, 'custom_benefits' => $benefit]]]);
    }

    private function pesan(array $benefit): Pemesanan
    {
        $this->post('/pemesanan', [
            'nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-7890', 'lokasi_acara' => 'Gedung Uji',
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(),
            'items' => [['layanan_id' => $this->l->id, 'jumlah' => 100, 'custom_benefits' => $benefit]],
        ])->assertSessionHasNoErrors();

        return Pemesanan::firstOrFail();
    }

    public function test_hapus_bawaan_berharga_mengurangi_subtotal(): void
    {
        $this->hitung(['Nasi'])->assertOk()
            ->assertJsonPath('items.0.penyesuaian', -700000)      // 100 x 5.000 + 200.000
            ->assertJsonPath('total', 6800000)->assertJsonPath('perlu_penawaran', false);
    }

    public function test_addon_tetap_dan_per_porsi_menambah_subtotal(): void
    {
        $semua = ['Nasi', 'Buah', 'Chafing dish'];

        // Teks bebas huruf, {addon_id}, dan {nama} dengan harga palsu: harga selalu dari server.
        $this->hitung([...$semua, 'PUDING', ['addon_id' => $this->sate->id, 'harga' => 1, 'tipe' => 'bawaan']])->assertOk()
            ->assertJsonPath('total', 7500000 + 400000 + 2500000)->assertJsonPath('perlu_penawaran', false)
            ->assertJsonPath('items.0.custom_benefits', [...$semua, 'PUDING', 'Live station sate'])
            ->assertJsonPath('items.0.rincian_harga.item.3.tipe', 'addon');
        $this->hitung([...$semua, ['nama' => 'Puding', 'harga' => 1]])->assertJsonPath('total', 7900000);
    }

    public function test_hanya_item_di_luar_katalog_yang_perlu_penawaran(): void
    {
        $this->hitung(['Nasi', 'Buah', 'Chafing dish', 'Kambing guling'])->assertOk()
            ->assertJsonPath('total', 7500000)->assertJsonPath('perlu_penawaran', true)
            ->assertJsonPath('items.0.rincian_harga.item.3.tipe', 'custom');
    }

    public function test_addon_nonaktif_atau_beda_kategori_tidak_dihargai(): void
    {
        $this->puding->update(['aktif' => false]);
        $this->sate->update(['kategori' => 'Wedding']);

        $this->hitung(['Nasi', 'Buah', 'Chafing dish', 'Puding', 'Live station sate'])->assertOk()
            ->assertJsonPath('total', 7500000)->assertJsonPath('perlu_penawaran', true);
        $this->hitung([['addon_id' => $this->puding->id]])->assertJsonValidationErrors('items.0.custom_benefits');
    }

    public function test_baris_ganda_digabung_dan_daftar_berbeda_ditolak(): void
    {
        $baris = fn (?array $b) => ['layanan_id' => $this->l->id, 'jumlah' => 50] + ($b === null ? [] : ['custom_benefits' => $b]);

        $this->postJson('/pemesanan/kalkulasi', ['items' => [$baris(['Nasi']), $baris(['nasi'])]])->assertOk()
            ->assertJsonPath('total', 6800000);                   // potongan tetap hanya sekali
        foreach ([[['Nasi'], ['Nasi', 'Puding']], [['Nasi'], null]] as [$a, $b]) {
            $this->postJson('/pemesanan/kalkulasi', ['items' => [$baris($a), $baris($b)]])->assertJsonValidationErrors('items');
        }
    }

    public function test_tersimpan_final_dan_ikut_jumlah_saat_admin_mengubah_rincian(): void
    {
        $p = $this->pesan(['Nasi', 'Chafing dish', 'Live station sate']);   // -500.000 (buah) + 2.500.000
        $d = $p->detail->first();
        $this->assertFalse($p->perluPenawaran());
        $this->assertNotNull($p->soft_lock_sampai);
        $this->assertSame(2000000, $d->penyesuaian);
        $this->assertSame(9500000, (int) $p->total_biaya);
        $this->get(route('pemesanan.status', $p))->assertOk()->assertSee('+ ' . rupiah(2000000));

        // Perubahan harga katalog tidak mengubah pesanan yang sudah ada.
        $this->sate->update(['harga' => 9000000]);
        $this->app['auth']->shouldUse('web');
        $admin = Admin::create(['nama' => 'Ike', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']);
        $this->actingAs($admin, 'web')->put(route('admin.pemesanan.rincian', $p), [
            'item' => [$d->id => ['jumlah' => 200, 'harga_satuan' => 75000]], 'diskon' => 0, 'alasan_rincian' => 'Tambah porsi',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1500000, $d->fresh()->penyesuaian);              // -200 x 5.000 + 2.500.000
        $this->assertSame(16500000, (int) $p->fresh()->total_biaya);
        $this->get(route('admin.pemesanan.show', $p))->assertOk();
        $this->get(route('admin.pemesanan.invoice', $p))->assertOk()->assertSee('Penyesuaian benefit');
    }

    public function test_admin_mengelola_addon_dan_harga_bawaan(): void
    {
        $this->app['auth']->shouldUse('web');
        $admin = Admin::create(['nama' => 'Ike', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']);
        $this->actingAs($admin, 'web');

        $this->postJson(route('admin.item-tambahan.store'), ['nama' => ' puding ', 'harga' => 1000, 'satuan' => 'tetap'])->assertJsonValidationErrors('nama');
        $this->postJson(route('admin.item-tambahan.store'), ['nama' => 'Kopi', 'harga' => 1000, 'satuan' => 'per_porsi'])->assertJsonValidationErrors('kategori');
        $this->postJson(route('admin.item-tambahan.store'), ['nama' => 'Kopi', 'harga' => 1000, 'satuan' => 'per_porsi', 'kategori' => 'Catering'])->assertCreated();
        $this->putJson(route('admin.item-tambahan.update', $this->puding), ['nama' => 'Puding', 'harga' => 6000, 'satuan' => 'tetap'])->assertOk();
        $this->getJson(route('admin.item-tambahan.index'))->assertOk()->assertJsonCount(3, 'data');
        $this->deleteJson(route('admin.item-tambahan.destroy', $this->sate))->assertOk();

        $dasar = ['nama' => 'Prasmanan', 'kategori' => 'Catering', 'deskripsi' => 'Paket uji', 'harga' => 75000];
        // Form lama (tanpa benefit_harga) tidak menghapus harga poin.
        $this->put(route('admin.layanan.update', $this->l), $dasar + ['benefit' => ['Nasi', 'Buah', 'Kerupuk']])->assertSessionHasNoErrors();
        $this->assertSame([null, 5000, null], array_column($this->l->fresh()->item_benefit, 'harga'));
        $this->assertSame(['Nasi', 'Buah', 'Kerupuk'], $this->l->fresh()->daftar_benefit);

        $this->put(route('admin.layanan.update', $this->l), $dasar + ['benefit' => ['Nasi', 'Buah'], 'benefit_harga' => [3000, '']])->assertSessionHasNoErrors();
        $this->assertSame([3000, null], array_column($this->l->fresh()->item_benefit, 'harga'));

        $this->put(route('admin.layanan.update', $this->l), $dasar + ['benefit' => ['Nasi'], 'benefit_harga' => [75000]])->assertSessionHasErrors('benefit_harga');
    }
}
