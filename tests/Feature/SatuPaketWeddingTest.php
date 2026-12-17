<?php

namespace Tests\Feature;

use App\Models\{Layanan, Pelanggan, Pemesanan};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Satu pemesanan maksimal 1 paket Wedding; baris lainnya Catering. */
class SatuPaketWeddingTest extends TestCase
{
    use RefreshDatabase;

    private const PESAN = 'Satu pemesanan hanya boleh berisi 1 paket Wedding (Anda memilih: Akad Intimate, Wedding Lengkap). Sisakan satu paket Wedding; baris lainnya hanya untuk Catering.';

    private Layanan $akad;
    private Layanan $lengkap;
    private Layanan $prasmanan;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false, 'ikes.pemesanan.maks_layanan' => 2]);
        $this->actingAs(Pelanggan::create([
            'nama' => 'Ayu', 'email' => 'ayu@ikes.test', 'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ]), 'pelanggan');

        $this->akad = $this->layanan('Akad Intimate', 'Wedding', 15_000_000);
        $this->lengkap = $this->layanan('Wedding Lengkap', 'Wedding', 35_000_000);
        $this->prasmanan = $this->layanan('Prasmanan', 'Catering', 75_000);
    }

    private function layanan(string $nama, string $kategori, int $harga): Layanan
    {
        return Layanan::create(['nama' => $nama, 'kategori' => $kategori, 'deskripsi' => 'Paket uji', 'harga' => $harga]);
    }

    private function items(Layanan ...$layanan): array
    {
        return array_map(fn (Layanan $l) => ['layanan_id' => $l->id, 'jumlah' => $l->kategori === 'Catering' ? 100 : 1], $layanan);
    }

    private function pesan(array $items)
    {
        return $this->from('/pemesanan')->post('/pemesanan', [
            'nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-7890', 'items' => $items,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(),
            'lokasi_acara' => 'Gedung Uji',
        ]);
    }

    public function test_dua_paket_wedding_berbeda_ditolak_saat_memesan(): void
    {
        $this->pesan($this->items($this->akad, $this->lengkap))
            ->assertRedirect('/pemesanan')
            ->assertSessionHasErrors(['items' => self::PESAN]);

        $this->assertDatabaseCount('pemesanan', 0);
        $this->assertDatabaseCount('detail_pemesanan', 0);
    }

    public function test_dua_paket_wedding_ditolak_saat_pratinjau_harga(): void
    {
        $this->postJson('/pemesanan/kalkulasi', ['items' => $this->items($this->akad, $this->lengkap)])
            ->assertStatus(422)
            ->assertJsonPath('errors.items.0', self::PESAN);
    }

    public function test_satu_wedding_dan_catering_tetap_lolos(): void
    {
        $items = $this->items($this->akad, $this->prasmanan);

        $this->postJson('/pemesanan/kalkulasi', ['items' => $items])->assertOk()->assertJsonPath('total', 22_500_000);
        $this->pesan($items)->assertSessionHasNoErrors();

        $this->assertCount(2, Pemesanan::firstOrFail()->detail);
    }

    public function test_dua_catering_berbeda_tetap_lolos(): void
    {
        $nasi = $this->layanan('Nasi Box', 'Catering', 30_000);

        $this->pesan($this->items($this->prasmanan, $nasi))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('pemesanan', 1);
    }

    public function test_form_memuat_keterangan_satu_paket_wedding(): void
    {
        $this->get('/pemesanan')->assertOk()
            ->assertSee('data-info-wedding', false)
            ->assertSee('Hanya boleh 1 paket Wedding per pemesanan');
    }
}
