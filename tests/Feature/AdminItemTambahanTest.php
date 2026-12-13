<?php

namespace Tests\Feature;

use App\Models\{Admin, ItemTambahan, Layanan};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Layar admin: katalog item tambahan dan harga poin benefit. */
class AdminItemTambahanTest extends TestCase
{
    use RefreshDatabase;

    private function masuk(): void
    {
        $this->actingAs(Admin::create(['nama' => 'Ike', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']), 'web');
    }

    public function test_tamu_tidak_bisa_membuka_halaman(): void
    {
        $this->get(route('admin.item-tambahan.index'))->assertRedirect(route('admin.login'));
    }

    public function test_admin_menambah_mengubah_menonaktifkan_dan_menghapus_lewat_form(): void
    {
        $this->masuk();
        $this->get(route('admin.item-tambahan.index'))->assertOk()->assertSee('Belum ada item tambahan')->assertSee('Item Tambahan');

        $this->post(route('admin.item-tambahan.store'), ['nama' => 'Photobooth', 'harga' => 1500000, 'satuan' => 'tetap', 'kategori' => '', 'aktif' => '1', 'form_id' => ''])
            ->assertSessionHasNoErrors()->assertRedirect();
        $item = ItemTambahan::firstOrFail();
        $this->assertTrue($item->aktif);
        $this->assertNull($item->kategori);
        $this->get(route('admin.item-tambahan.index'))->assertSee('Photobooth')->assertSee(rupiah(1500000));

        // Checkbox tidak dicentang: hanya input tersembunyi aktif=0 yang terkirim.
        $this->put(route('admin.item-tambahan.update', $item), ['nama' => 'Photobooth', 'harga' => 2000000, 'satuan' => 'tetap', 'aktif' => '0'])
            ->assertSessionHasNoErrors();
        $this->assertFalse($item->fresh()->aktif);
        $this->assertSame(2000000, $item->fresh()->harga);

        $this->patch(route('admin.item-tambahan.aktif', $item))->assertSessionHas('ok');
        $this->assertTrue($item->fresh()->aktif);

        $this->delete(route('admin.item-tambahan.destroy', $item));
        $this->assertSame(0, ItemTambahan::count());
    }

    public function test_validasi_gagal_membuka_kembali_form_dengan_pesan_indonesia(): void
    {
        $this->masuk();

        $this->from(route('admin.item-tambahan.index'))->followingRedirects()
            ->post(route('admin.item-tambahan.store'), ['nama' => 'Kopi', 'harga' => 0, 'satuan' => 'tetap', 'form_id' => ''])
            ->assertOk()->assertSee('Harga minimal Rp 1.')->assertSee('const lama =', false);
    }

    public function test_harga_poin_benefit_tersimpan_sesuai_kategori(): void
    {
        $this->masuk();
        $dasar = ['nama' => 'Paket', 'deskripsi' => 'Uji', 'harga' => 100000, 'benefit' => ['Satu', 'Dua'], 'benefit_harga' => ['5000', ''], 'benefit_satuan' => ['per_porsi', 'per_porsi']];

        $this->post(route('admin.layanan.store'), $dasar + ['kategori' => 'Wedding'])->assertSessionHasNoErrors();
        $l = Layanan::firstOrFail();
        $this->assertSame([5000, null], array_column($l->item_benefit, 'harga'));
        $this->assertSame('tetap', $l->item_benefit[0]['satuan']);

        $this->put(route('admin.layanan.update', $l), $dasar + ['kategori' => 'Catering'])->assertSessionHasNoErrors();
        $this->assertSame('per_porsi', $l->fresh()->item_benefit[0]['satuan']);
        $this->get(route('admin.layanan.index'))->assertOk()->assertSee('1 berharga');
    }
}
