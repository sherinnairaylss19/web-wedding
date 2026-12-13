<?php

namespace Tests\Feature;

use App\Models\{ItemTambahan, Layanan};
use Database\Seeders\{BenefitLayananSeeder, ItemTambahanSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Data harga bawaan seeder harus memenuhi aturan validasi admin dan tidak menimpa ubahan admin. */
class KatalogHargaSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_total_harga_benefit_di_bawah_harga_jual(): void
    {
        $this->seed();

        $this->assertSame(count(BenefitLayananSeeder::DATA), Layanan::count());
        foreach (Layanan::all() as $l) {
            $item = collect($l->item_benefit);
            $total = $item->sum('harga');
            $this->assertGreaterThan(0, $total, $l->nama);
            $this->assertLessThan($l->harga, $total, $l->nama);
            $tanpaHarga = array_keys(array_filter(BenefitLayananSeeder::DATA[$l->nama], fn ($h) => $h === null));
            $this->assertSame($tanpaHarga, $item->whereNull('harga')->pluck('nama')->values()->all(), $l->nama);
            $satuan = $l->kategori === 'Catering' ? ItemTambahan::SATUAN_PER_PORSI : ItemTambahan::SATUAN_TETAP;
            $this->assertSame([$satuan], $item->pluck('satuan')->unique()->values()->all(), $l->nama);
        }
    }

    public function test_katalog_add_on_valid_dan_namanya_tidak_bentrok_dengan_benefit(): void
    {
        $this->seed();

        $this->assertSame(38, ItemTambahan::aktif()->count());
        $this->assertSame(0, ItemTambahan::where('satuan', ItemTambahan::SATUAN_PER_PORSI)
            ->where(fn ($q) => $q->whereNull('kategori')->orWhere('kategori', '!=', 'Catering'))->count());
        $benefit = Layanan::all()->flatMap(fn ($l) => $l->daftar_benefit)->map(fn ($n) => mb_strtolower($n));
        $this->assertEmpty(ItemTambahan::pluck('nama')->map(fn ($n) => mb_strtolower($n))->intersect($benefit)->all());
    }

    public function test_menjalankan_ulang_tidak_menimpa_ubahan_admin(): void
    {
        $this->seed();
        $l = Layanan::where('nama', 'Nasi Box Premium')->firstOrFail();
        $l->update(['benefit' => [['nama' => 'Nasi putih', 'harga' => 7777, 'satuan' => 'per_porsi'], 'Menu buatan admin']]);
        ItemTambahan::where('nama', 'Puding')->update(['harga' => 9999]);

        $this->seed([BenefitLayananSeeder::class, ItemTambahanSeeder::class]);

        $this->assertSame(['Nasi putih' => 7777, 'Menu buatan admin' => null], array_column($l->fresh()->item_benefit, 'harga', 'nama'));
        $this->assertSame(9999, ItemTambahan::where('nama', 'Puding')->value('harga'));
        $this->assertSame(38, ItemTambahan::count());
    }
}
