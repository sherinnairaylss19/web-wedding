<?php

namespace Tests\Feature;

use App\Models\{Admin, Layanan, Pelanggan, Pemesanan};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Satu pemesanan maksimal 1 paket Wedding; layanan Catering berbeda boleh banyak; tidak boleh ada layanan ganda. */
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
        config(['ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false, 'ikes.dp_persen' => 50]);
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

    /** @return Layanan[] */
    private function banyakCatering(int $n): array
    {
        return array_map(fn (int $i) => $this->layanan("Menu $i", 'Catering', 10_000), range(1, $n));
    }

    private function sebagaiAdmin(): static
    {
        $this->app['auth']->shouldUse('web');
        $admin = Admin::first() ?? Admin::create(['nama' => 'Ike', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']);

        return $this->actingAs($admin, 'web');
    }

    public function test_satu_wedding_dan_banyak_catering_dengan_dp_dan_pelunasan(): void
    {
        // 12 baris: melewati batas lama (2 layanan dan 10 baris).
        $items = $this->items($this->akad, ...$this->banyakCatering(11));

        $this->postJson('/pemesanan/kalkulasi', ['items' => $items])->assertOk()
            ->assertJsonPath('total', 26_000_000)->assertJsonPath('dp', 13_000_000);
        $this->pesan($items)->assertSessionHasNoErrors();

        $p = Pemesanan::firstOrFail();
        $this->assertCount(12, $p->detail);
        $this->assertSame(26_000_000, (int) $p->total_biaya);
        $this->assertSame(13_000_000, (int) $p->dpTarget());

        foreach (['DP' => 'Dikonfirmasi', 'Pelunasan' => 'Dikonfirmasi'] as $jenis => $status) {
            $this->sebagaiAdmin()->post(route('admin.pemesanan.bayar', $p), [
                'jenis_pembayaran' => $jenis, 'metode_bayar' => 'Tunai', 'nominal' => 13_000_000, 'tanggal_bayar' => today()->toDateString(),
            ])->assertSessionHasNoErrors();
            $this->assertSame($status, $p->fresh()->status_pemesanan);
        }
        $this->assertSame('Lunas', $p->fresh()->status_pembayaran);
    }

    public function test_dua_wedding_di_antara_banyak_catering_tetap_ditolak(): void
    {
        $items = $this->items($this->akad, $this->prasmanan, ...[...$this->banyakCatering(3), $this->lengkap]);

        $this->pesan($items)->assertSessionHasErrors(['items' => self::PESAN]);
        $this->assertDatabaseCount('pemesanan', 0);
    }

    public function test_catering_ganda_di_antara_banyak_catering_ditolak(): void
    {
        [$a, $b] = $this->banyakCatering(2);
        $items = $this->items($a, $this->prasmanan, $b, $this->prasmanan);

        $this->pesan($items)->assertSessionHasErrors(['items.1.layanan_id', 'items.3.layanan_id']);
        $this->postJson('/pemesanan/kalkulasi', ['items' => $items])->assertStatus(422);
        $this->assertDatabaseCount('pemesanan', 0);
    }

    public function test_admin_tidak_bisa_melanggar_aturan_lewat_ubah_rincian(): void
    {
        $this->pesan($this->items($this->akad, $this->prasmanan))->assertSessionHasNoErrors();
        $p = Pemesanan::firstOrFail();
        $wedding = $p->detail()->where('layanan_id', $this->akad->id)->firstOrFail();
        $ubah = fn (array $baris, array $baru = []) => $this->sebagaiAdmin()->put(route('admin.pemesanan.rincian', $p), [
            'item' => [$wedding->id => $baris + ['jumlah' => 1, 'harga_satuan' => 15_000_000]],
            'baru' => $baru, 'diskon' => 0, 'alasan_rincian' => 'Uji aturan',
        ]);

        $ubah([], ['layanan_id' => $this->prasmanan->id, 'jumlah' => 50])->assertSessionHasErrors('rincian');
        $ubah([], ['layanan_id' => $this->lengkap->id, 'jumlah' => 1])->assertSessionHasErrors('rincian');
        $ubah(['jumlah' => 2])->assertSessionHasErrors('rincian');
        $ubah(['hapus' => 1], ['layanan_id' => $this->lengkap->id, 'jumlah' => 2])->assertSessionHasErrors('rincian');
        $this->assertSame(22_500_000, (int) $p->fresh()->total_biaya);
        $this->assertCount(2, $p->detail()->get());

        // Mengganti paket Wedding (hapus + tambah) tetap boleh, begitu juga menambah Catering lain.
        $ubah(['hapus' => 1], ['layanan_id' => $this->lengkap->id, 'jumlah' => 1])->assertSessionHasNoErrors();
        $this->assertSame(42_500_000, (int) $p->fresh()->total_biaya);
        [$menu] = $this->banyakCatering(1);
        $this->sebagaiAdmin()->put(route('admin.pemesanan.rincian', $p), [
            'item' => [$p->detail()->where('layanan_id', $this->lengkap->id)->value('id') => ['jumlah' => 1, 'harga_satuan' => 35_000_000]],
            'baru' => ['layanan_id' => $menu->id, 'jumlah' => 100], 'diskon' => 0, 'alasan_rincian' => 'Tambah menu',
        ])->assertSessionHasNoErrors();
        $this->assertSame(43_500_000, (int) $p->fresh()->total_biaya);
    }

    public function test_form_memuat_keterangan_satu_paket_wedding(): void
    {
        $this->get('/pemesanan')->assertOk()
            ->assertSee('data-info-wedding', false)
            ->assertSee('Hanya boleh 1 paket Wedding per pemesanan');
    }
}
