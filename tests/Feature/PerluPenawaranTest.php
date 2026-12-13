<?php

namespace Tests\Feature;

use App\Models\{Admin, Layanan, NotifikasiPesanan, Pelanggan, Pembayaran, Pemesanan};
use App\Services\PelepasanKedaluwarsaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Tahap 3: konfirmasi, DP, soft-lock, dan invoice ditahan selama pesanan masih perlu penawaran. */
class PerluPenawaranTest extends TestCase
{
    use RefreshDatabase;

    private Pelanggan $pel;
    private Pemesanan $p;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false, 'ikes.dp_persen' => 50, 'ikes.pemesanan.soft_lock_jam' => 24]);

        $this->pel = Pelanggan::create(['nama' => 'Ayu', 'email' => 'ayu@ikes.test', 'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123')]);
        $l = Layanan::create(['nama' => 'Prasmanan', 'kategori' => 'Catering', 'deskripsi' => 'Paket uji', 'harga' => 75000, 'benefit' => ['Nasi', 'Ayam']]);

        $this->actingAs($this->pel, 'pelanggan')->post('/pemesanan', [
            'nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-7890', 'lokasi_acara' => 'Gedung Uji',
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(),
            'items' => [['layanan_id' => $l->id, 'jumlah' => 100, 'custom_benefits' => ['Nasi', 'Puding']]],
        ])->assertSessionHasNoErrors();

        $this->p = Pemesanan::firstOrFail();
        // actingAs pelanggan menjadikan guard itu bawaan; rute admin memakai guard 'web'.
        $this->app['auth']->shouldUse('web');
    }

    private function sebagaiAdmin(): static
    {
        $admin = Admin::first() ?? Admin::create(['nama' => 'Ike', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']);

        return $this->actingAs($admin, 'web');
    }

    private function bayar(int $nominal = 3_750_000)
    {
        return $this->sebagaiAdmin()->post(route('admin.pemesanan.bayar', $this->p), [
            'jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => $nominal, 'tanggal_bayar' => today()->toDateString(),
        ]);
    }

    private function tetapkan(int $harga, array $item = [])
    {
        $d = $this->p->detail()->firstOrFail();

        return $this->sebagaiAdmin()->put(route('admin.pemesanan.rincian', $this->p), [
            'item' => [$d->id => ['jumlah' => 100, 'harga_satuan' => $harga] + $item],
            'diskon' => 0, 'alasan_rincian' => 'Penawaran benefit',
        ]);
    }

    public function test_pesanan_baru_tanpa_tenggat_dan_tidak_dilepas_otomatis(): void
    {
        $this->assertTrue($this->p->menungguHarga());
        $this->assertNull($this->p->soft_lock_sampai);
        $this->assertSame(Pemesanan::KUNCI_HARGA, $this->p->statusKunci()['kode']);

        $this->p->update(['soft_lock_sampai' => now()->subHour()]);   // data lama yang sudah punya tenggat
        app(PelepasanKedaluwarsaService::class)->lepasSemua();
        $this->assertSame('Menunggu Konfirmasi', $this->p->fresh()->status_pemesanan);
    }

    public function test_pembayaran_konfirmasi_status_dan_invoice_ditahan(): void
    {
        $this->bayar()->assertSessionHasErrors('pembayaran');
        $this->sebagaiAdmin()->patch(route('admin.pemesanan.status', $this->p), ['status_pemesanan' => 'Dikonfirmasi'])
            ->assertSessionHasErrors('status_pemesanan');
        $this->sebagaiAdmin()->get(route('admin.pemesanan.invoice', $this->p))->assertSessionHasErrors('invoice');

        $this->actingAs($this->pel, 'pelanggan')->post(route('pemesanan.konfirmasi.store', $this->p), [
            'jenis_pembayaran' => 'DP', 'kanal' => Pembayaran::KANAL_VA, 'nominal' => 3_750_000,
            'tanggal_bayar' => now('Asia/Jakarta')->toDateString(), 'referensi' => 'VA-1',
        ])->assertSessionHasErrors('konfirmasi');

        // Pembayaran yang sudah ada sebelumnya tidak mengonfirmasi pesanan.
        $this->p->pembayaran()->create(['jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => 5_000_000, 'tanggal_bayar' => today()->toDateString()]);
        $this->p->refreshPembayaran();
        $this->assertSame('Menunggu Konfirmasi', $this->p->status_pemesanan);

        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
        $this->assertDatabaseCount('invoice', 0);
    }

    public function test_pembatalan_tetap_boleh(): void
    {
        $this->sebagaiAdmin()->patch(route('admin.pemesanan.status', $this->p), ['status_pemesanan' => 'Dibatalkan'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Dibatalkan', $this->p->fresh()->status_pemesanan);
    }

    public function test_harga_baru_mematikan_penanda_dan_memulai_tenggat_dp(): void
    {
        $this->tetapkan(80_000)->assertSessionHasNoErrors();

        $p = $this->p->fresh();
        $this->assertFalse($p->perluPenawaran());
        $this->assertTrue($p->dalamSoftLock());
        $this->assertSame(8_000_000, (int) $p->total_biaya);
        $this->assertDatabaseHas('notifikasi_pesanan', ['tipe_penerima' => NotifikasiPesanan::TIPE_PELANGGAN, 'judul' => 'Harga pesanan sudah ditetapkan']);

        $this->bayar(4_000_000)->assertSessionHasNoErrors();
        $this->assertSame('Dikonfirmasi', $p->fresh()->status_pemesanan);
    }

    public function test_harga_sama_butuh_centang_final(): void
    {
        $this->tetapkan(75_000)->assertSessionHasNoErrors();
        $this->assertTrue($this->p->fresh()->perluPenawaran());

        $this->tetapkan(75_000, ['tetapkan' => 1])->assertSessionHasNoErrors();
        $this->assertFalse($this->p->fresh()->perluPenawaran());
    }

    public function test_benefit_dan_status_tampil_untuk_admin_dan_klien(): void
    {
        $this->sebagaiAdmin()->get(route('admin.pemesanan.show', $this->p))->assertOk()
            ->assertSee('Perlu penawaran')->assertSee('diubah dari katalog')->assertSee('Puding')->assertSee('Dihapus');

        $this->actingAs($this->pel, 'pelanggan');
        foreach ([route('pemesanan.status', $this->p), route('akun')] as $url) {
            $this->get($url)->assertOk()->assertSee('menunggu penetapan harga dari admin')->assertSee('Puding')->assertSee(rupiah(75000));
        }

        $teks = $this->p->daftarLayananTeks();
        $this->assertStringContainsString('Tambah benefit: Puding', $teks);
        $this->assertStringContainsString('Tanpa benefit: Ayam', $teks);
        $this->assertStringContainsString('Benefit final: Nasi; Puding', $teks);
    }
}
