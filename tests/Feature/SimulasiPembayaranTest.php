<?php

namespace Tests\Feature;

use App\Models\{Klien, Layanan, Pelanggan, Pembayaran, Pemesanan, TransaksiPembayaran};
use Database\Seeders\DemoPembayaranSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Perintah `pembayaran:simulasi` dan DemoPembayaranSeeder (langkah 2): simulasi pembayaran VA dinamis tanpa internet untuk demo/expo.
 * Notifikasi masuk lewat jalur webhook yang sama dengan gateway sungguhan (lihat PembayaranGatewayTest untuk aturan bisnisnya), jadi
 * yang diuji di sini: opsi perintah, pengaman lingkungan, penggunaan ulang VA, dan skenario seeder dari awal sampai akhir.
 * Total biaya uji manual Rp 10.000.000 (DP Rp 5.000.000); pesanan seeder memakai paket Wedding Lengkap Rp 35.000.000 (DP Rp 17.500.000).
 */
class SimulasiPembayaranTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ikes.fonnte_token' => null, 'ikes.dp_persen' => 50,
            'ikes.pemesanan.soft_lock_jam' => 24, 'ikes.notifikasi.pengingat_soft_lock_jam' => 6, 'ikes.notifikasi.email_pengingat' => false,
            'pembayaran.gateway.driver' => 'fake', 'pembayaran.gateway.fake.secret' => 'rahasia-tes-lokal',
            'pembayaran.demo.password' => null,
        ]);
    }

    /* ---------- Pembantu ---------- */

    private function pesanan(array $o = []): Pemesanan
    {
        $this->akun++;
        $this->urut++;
        $pel = Pelanggan::create([
            'nama' => 'Rina ' . $this->akun, 'email' => "rina{$this->akun}@ikes.test",
            'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ]);
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        return Pemesanan::create(array_merge([
            'kode' => sprintf('IKG-2026-%03d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji',
            'total_biaya' => 10_000_000, 'status_pemesanan' => 'Menunggu Konfirmasi',
        ], $o));
    }

    private function bayarTunai(Pemesanan $p, int $nominal): void
    {
        $p->pembayaran()->create(['jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => $nominal, 'tanggal_bayar' => today()->toDateString()]);
        $p->refreshPembayaran();
    }

    private function menungguHarga(Pemesanan $p): void
    {
        $l = Layanan::create(['nama' => 'Wedding Uji ' . $p->id, 'kategori' => 'Wedding', 'deskripsi' => 'Paket uji', 'harga' => 10_000_000]);
        $p->detail()->create([
            'layanan_id' => $l->id, 'jumlah' => 1, 'harga_satuan' => 10_000_000, 'subtotal' => 10_000_000,
            'rincian_harga' => ['perlu_penawaran' => true],
        ]);
    }

    /** Pesanan hasil seeder untuk satu skenario (yang terbaru bila seeder dijalankan lebih dari sekali). */
    private function demo(string $tag): Pemesanan
    {
        return Pemesanan::where('catatan', sprintf(DemoPembayaranSeeder::TANDA, $tag))->latest('id')->firstOrFail();
    }

    /* ---------- Perintah: alur normal ---------- */

    public function test_dp_menerbitkan_va_lalu_menerima_pembayaran(): void
    {
        $p = $this->pesanan(['soft_lock_sampai' => now()->addDay()]);

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode])
            ->expectsOutputToContain('VA baru diterbitkan')
            ->expectsOutputToContain('Notifikasi 1 (berhasil): diterima')
            ->assertExitCode(0);

        $t = TransaksiPembayaran::sole();
        $this->assertSame('DP', $t->jenis);
        $this->assertSame(5_000_000, $t->nominal);
        $this->assertSame(TransaksiPembayaran::DIBAYAR, $t->status);
        $this->assertSame('fake', $t->gateway);
        $this->assertTrue($t->kedaluwarsa_pada->equalTo($p->fresh()->soft_lock_sampai));   // VA DP mengikuti soft-lock

        $bayar = Pembayaran::sole();
        $this->assertSame(Pembayaran::KANAL_VA_DINAMIS, $bayar->kanal);
        $this->assertSame('Dikonfirmasi', $p->fresh()->status_pemesanan);
        $this->assertSame('DP', $p->fresh()->status_pembayaran);
    }

    public function test_kode_huruf_kecil_dan_jenis_tanpa_peka_huruf_dikenali(): void
    {
        $p = $this->pesanan();
        $this->bayarTunai($p, 5_000_000);

        $this->artisan('pembayaran:simulasi', ['kode' => strtolower($p->kode), '--jenis' => 'pelunasan'])
            ->expectsOutputToContain('Notifikasi 1 (berhasil): diterima')
            ->assertExitCode(0);

        $t = TransaksiPembayaran::sole();
        $this->assertSame('Pelunasan', $t->jenis);
        $this->assertSame(5_000_000, $t->nominal);
        $this->assertSame("{$p->kode}-LUNAS-1", $t->order_id);
        $this->assertSame('Lunas', $p->fresh()->status_pembayaran);
        $this->assertSame(0, $p->fresh()->sisa());
    }

    public function test_tagihan_dp_memakai_kekurangan_dp(): void
    {
        $p = $this->pesanan();
        $this->bayarTunai($p, 3_000_000);   // DP kebijakan Rp 5 jt, baru terbayar Rp 3 jt
        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode])->assertExitCode(0);

        $this->assertSame(2_000_000, TransaksiPembayaran::sole()->nominal);
        $p->refresh();
        $this->assertSame(5_000_000, $p->terbayar());
        $this->assertSame('Dikonfirmasi', $p->status_pemesanan);
    }

    /* ---------- Perintah: skenario pengaman ---------- */

    public function test_salah_nominal_ditandai_perlu_ditinjau(): void
    {
        $p = $this->pesanan();

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--nominal' => '1000000'])
            ->expectsOutputToContain('Notifikasi 1 (berhasil): ditinjau')
            ->expectsOutputToContain('Perlu Ditinjau')
            ->assertExitCode(0);

        $this->assertSame(TransaksiPembayaran::PERLU_DITINJAU, TransaksiPembayaran::sole()->status);
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame('Belum Bayar', $p->fresh()->status_pembayaran);
    }

    public function test_va_kedaluwarsa_tanpa_pembayaran(): void
    {
        $p = $this->pesanan();

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--status' => 'kedaluwarsa'])
            ->expectsOutputToContain('Notifikasi 1 (kedaluwarsa): kedaluwarsa')
            ->assertExitCode(0);

        $this->assertSame(TransaksiPembayaran::KEDALUWARSA, TransaksiPembayaran::sole()->status);
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);
    }

    public function test_notifikasi_dua_kali_tidak_membuat_pembayaran_ganda(): void
    {
        $p = $this->pesanan();

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--ulang' => true])
            ->expectsOutputToContain('Notifikasi 1 (berhasil): diterima')
            ->expectsOutputToContain('Notifikasi 2 (berhasil): duplikat')
            ->assertExitCode(0);

        $this->assertSame(1, Pembayaran::count());
        $this->assertSame(5_000_000, $p->fresh()->terbayar());
    }

    public function test_signature_palsu_ditolak_dan_tidak_mengubah_apa_pun(): void
    {
        $p = $this->pesanan();

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--signature-salah' => true])
            ->expectsOutputToContain('signature_salah')
            ->assertExitCode(0);

        $this->assertSame(TransaksiPembayaran::MENUNGGU, TransaksiPembayaran::sole()->status);
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame('Belum Bayar', $p->fresh()->status_pembayaran);
    }

    public function test_pesanan_perlu_penawaran_memberi_peringatan_dan_dana_ditinjau(): void
    {
        $p = $this->pesanan();
        $this->menungguHarga($p);

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode])
            // Satu ekspektasi saja: PendingCommand mencocokkan tiap ekspektasi dengan satu baris keluaran, sehingga dua ekspektasi
            // pada baris peringatan yang sama membuat yang kedua tidak pernah terpenuhi.
            ->expectsOutputToContain('PERINGATAN: Pesanan menunggu penetapan harga (perlu penawaran)')
            ->expectsOutputToContain('Notifikasi 1 (berhasil): ditinjau')
            ->assertExitCode(0);

        $this->assertSame(0, Pembayaran::count());
        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);
    }

    /* ---------- Perintah: penggunaan ulang VA ---------- */

    public function test_va_yang_menunggu_dipakai_ulang_dan_opsi_baru_membatalkannya(): void
    {
        $p = $this->pesanan();

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--status' => 'menunggu'])
            ->expectsOutputToContain('VA baru diterbitkan')->assertExitCode(0);
        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--status' => 'menunggu'])
            ->expectsOutputToContain('Memakai VA yang sudah ada')->assertExitCode(0);
        $this->assertSame(1, TransaksiPembayaran::count());

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--status' => 'menunggu', '--baru' => true])
            ->expectsOutputToContain('VA baru diterbitkan')->assertExitCode(0);

        $this->assertSame(2, TransaksiPembayaran::count());
        $pertama = TransaksiPembayaran::orderBy('id')->first();
        $kedua = TransaksiPembayaran::orderByDesc('id')->first();
        $this->assertSame(TransaksiPembayaran::DIBATALKAN, $pertama->status);
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $kedua->status);
        $this->assertNotSame($pertama->order_id, $kedua->order_id);
        $this->assertNotSame($pertama->nomor_va, $kedua->nomor_va);
    }

    public function test_tidak_ada_tagihan_bila_dp_sudah_terpenuhi_atau_sudah_lunas(): void
    {
        $dpSudah = $this->pesanan();
        $this->bayarTunai($dpSudah, 5_000_000);
        $this->artisan('pembayaran:simulasi', ['kode' => $dpSudah->kode])
            ->expectsOutputToContain('DP pesanan ini sudah terpenuhi')->assertExitCode(1);

        $lunas = $this->pesanan();
        $this->bayarTunai($lunas, 10_000_000);
        $this->artisan('pembayaran:simulasi', ['kode' => $lunas->kode, '--jenis' => 'Pelunasan'])
            ->expectsOutputToContain('sudah lunas')->assertExitCode(1);

        $this->assertSame(0, TransaksiPembayaran::count());
    }

    /* ---------- Perintah: masa berlaku VA dan soft-lock ---------- */

    public function test_pesanan_dilepas_soft_lock_lebih_dulu_maka_dana_ditinjau(): void
    {
        $p = $this->pesanan(['soft_lock_sampai' => now()->subMinutes(5)]);

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--status' => 'menunggu'])
            ->expectsOutputToContain('melewati kedaluwarsa_pada')->assertExitCode(0);
        $this->artisan('pemesanan:lepas-kedaluwarsa')
            ->expectsOutputToContain('1 pemesanan kedaluwarsa dilepas.')->assertExitCode(0);
        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--dibayar-menit-lalu' => '10'])
            ->expectsOutputToContain('Notifikasi 1 (berhasil): ditinjau')->assertExitCode(0);

        $this->assertSame(0, Pembayaran::count());
        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
        $this->assertSame(TransaksiPembayaran::PERLU_DITINJAU, TransaksiPembayaran::sole()->status);
    }

    public function test_pembayaran_tepat_waktu_lebih_dulu_mengunci_pesanan_dari_pelepasan(): void
    {
        $p = $this->pesanan(['soft_lock_sampai' => now()->subMinutes(5)]);

        // Dibayar 10 menit lalu, 5 menit sebelum tenggat soft-lock/kedaluwarsa VA: diterima.
        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--dibayar-menit-lalu' => '10'])
            ->expectsOutputToContain('Notifikasi 1 (berhasil): diterima')->assertExitCode(0);
        $this->artisan('pemesanan:lepas-kedaluwarsa')
            ->expectsOutputToContain('Tidak ada pemesanan kedaluwarsa.')->assertExitCode(0);

        $this->assertSame('Dikonfirmasi', $p->fresh()->status_pemesanan);
        $this->assertSame(1, Pembayaran::count());
    }

    /* ---------- Perintah: masukan salah dan pengaman lingkungan ---------- */

    public function test_pesanan_tidak_ditemukan(): void
    {
        $this->artisan('pembayaran:simulasi', ['kode' => 'IKG-1999-999'])
            ->expectsOutputToContain('tidak ditemukan')->assertExitCode(1);

        $this->assertSame(0, TransaksiPembayaran::count());
    }

    public function test_opsi_tidak_valid_ditolak_tanpa_mengubah_apa_pun(): void
    {
        $p = $this->pesanan();

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--jenis' => 'cicilan'])
            ->expectsOutputToContain('--jenis')->assertExitCode(1);
        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--status' => 'aneh'])
            ->expectsOutputToContain('--status')->assertExitCode(1);
        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--nominal' => '5.000.000'])
            ->expectsOutputToContain('--nominal')->assertExitCode(1);
        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--dibayar-menit-lalu' => '-1'])
            ->expectsOutputToContain('--dibayar-menit-lalu')->assertExitCode(1);

        $this->assertSame(0, TransaksiPembayaran::count());
        $this->assertSame(0, Pembayaran::count());
    }

    public function test_ditolak_bila_gateway_bukan_fake(): void
    {
        $p = $this->pesanan();
        config(['pembayaran.gateway.driver' => 'off']);

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode])
            ->expectsOutputToContain('PEMBAYARAN_GATEWAY=fake')->assertExitCode(1);

        $this->assertSame(0, TransaksiPembayaran::count());
    }

    public function test_ditolak_di_produksi_walau_gateway_fake(): void
    {
        $p = $this->pesanan();
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode])
            ->expectsOutputToContain('APP_ENV=local')->assertExitCode(1);

        $this->assertSame(0, TransaksiPembayaran::count());
        $this->assertSame(0, Pembayaran::count());
    }

    /* ---------- Seeder demo ---------- */

    public function test_seeder_membuat_akun_demo_dan_enam_skenario(): void
    {
        config(['pembayaran.demo.password' => 'rahasia-demo-uji-123']);

        $this->seed(DemoPembayaranSeeder::class);

        $akun = Pelanggan::where('email', DemoPembayaranSeeder::EMAIL_AKUN)->firstOrFail();
        $this->assertTrue(Hash::check('rahasia-demo-uji-123', $akun->password));
        $this->assertNotNull($akun->email_verified_at);

        $this->assertSame(6, Pemesanan::where('catatan', 'like', '[DEMO-PEMBAYARAN:%')->count());
        $this->assertSame(6, Pemesanan::where('pelanggan_id', $akun->id)->count());

        $dp = $this->demo('dp');
        $this->assertSame(35_000_000, (int) $dp->total_biaya);
        $this->assertSame('Belum Bayar', $dp->status_pembayaran);
        $this->assertTrue($dp->dalamSoftLock());
        $this->assertFalse($dp->menungguHarga());

        $pelunasan = $this->demo('pelunasan');
        $this->assertSame('DP', $pelunasan->status_pembayaran);
        $this->assertSame('Dikonfirmasi', $pelunasan->status_pemesanan);
        $this->assertSame(17_500_000, $pelunasan->terbayar());

        $penawaran = $this->demo('perlu-penawaran');
        $this->assertTrue($penawaran->menungguHarga());
        $this->assertNull($penawaran->soft_lock_sampai);

        $hampir = $this->demo('soft-lock-hampir-habis');
        $this->assertTrue($hampir->soft_lock_sampai->isFuture());
        $this->assertTrue($hampir->soft_lock_sampai->lt(now()->addHour()));

        $lewat = $this->demo('soft-lock-lewat');
        $this->assertTrue($lewat->soft_lock_sampai->isPast());
        $va = TransaksiPembayaran::where('pemesanan_id', $lewat->id)->sole();
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $va->status);
        $this->assertSame('DP', $va->jenis);
        $this->assertSame(17_500_000, $va->nominal);
        $this->assertTrue($va->kedaluwarsa_pada->equalTo($lewat->soft_lock_sampai));
    }

    public function test_seeder_tanpa_password_di_env_membuat_password_acak(): void
    {
        $this->seed(DemoPembayaranSeeder::class);

        $akun = Pelanggan::where('email', DemoPembayaranSeeder::EMAIL_AKUN)->firstOrFail();
        $this->assertNotSame('', (string) $akun->password);
        $this->assertFalse(Hash::check('', $akun->password));
    }

    public function test_seeder_dijalankan_dua_kali_menambah_set_baru_tanpa_bentrok(): void
    {
        $this->seed(DemoPembayaranSeeder::class);
        $this->seed(DemoPembayaranSeeder::class);

        $this->assertSame(1, Pelanggan::where('email', DemoPembayaranSeeder::EMAIL_AKUN)->count());
        $this->assertSame(12, Pemesanan::where('catatan', 'like', '[DEMO-PEMBAYARAN:%')->count());
        $this->assertSame(12, Pemesanan::where('catatan', 'like', '[DEMO-PEMBAYARAN:%')->distinct()->count('kode'));
        $this->assertSame(6, Klien::where('nama', 'like', 'Demo Expo %')->count());
    }

    public function test_seeder_menolak_gateway_bukan_fake_dan_produksi(): void
    {
        config(['pembayaran.gateway.driver' => 'off']);
        app(DemoPembayaranSeeder::class)->run();
        $this->assertSame(0, Pemesanan::count());
        $this->assertSame(0, Pelanggan::count());

        config(['pembayaran.gateway.driver' => 'fake']);
        $this->app->detectEnvironment(fn () => 'production');
        app(DemoPembayaranSeeder::class)->run();
        $this->assertSame(0, Pemesanan::count());
        $this->assertSame(0, Pelanggan::count());
    }

    /* ---------- Skenario seeder dari awal sampai akhir ---------- */

    public function test_skenario_dp_dan_salah_nominal(): void
    {
        $this->seed(DemoPembayaranSeeder::class);

        $dp = $this->demo('dp');
        $this->artisan('pembayaran:simulasi', ['kode' => $dp->kode])
            ->expectsOutputToContain('Notifikasi 1 (berhasil): diterima')->assertExitCode(0);
        $this->assertSame('Dikonfirmasi', $dp->fresh()->status_pemesanan);
        $this->assertSame(17_500_000, $dp->fresh()->terbayar());

        $salah = $this->demo('salah-nominal');
        $this->artisan('pembayaran:simulasi', ['kode' => $salah->kode, '--nominal' => '1000000'])
            ->expectsOutputToContain('Notifikasi 1 (berhasil): ditinjau')->assertExitCode(0);
        $this->assertSame(0, $salah->fresh()->terbayar());
        $this->assertSame(TransaksiPembayaran::PERLU_DITINJAU, TransaksiPembayaran::where('pemesanan_id', $salah->id)->sole()->status);
    }

    public function test_skenario_pelunasan(): void
    {
        $this->seed(DemoPembayaranSeeder::class);
        $p = $this->demo('pelunasan');

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--jenis' => 'Pelunasan'])
            ->expectsOutputToContain('Notifikasi 1 (berhasil): diterima')->assertExitCode(0);

        $p->refresh();
        $this->assertSame('Lunas', $p->status_pembayaran);
        $this->assertSame(0, $p->sisa());
    }

    public function test_skenario_perlu_penawaran(): void
    {
        $this->seed(DemoPembayaranSeeder::class);
        $p = $this->demo('perlu-penawaran');

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode])
            ->expectsOutputToContain('PERINGATAN')
            ->expectsOutputToContain('Notifikasi 1 (berhasil): ditinjau')->assertExitCode(0);

        $this->assertSame(0, $p->fresh()->terbayar());
        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);
    }

    public function test_skenario_soft_lock_hampir_habis_diingatkan_lalu_dibayar(): void
    {
        $this->seed(DemoPembayaranSeeder::class);
        $p = $this->demo('soft-lock-hampir-habis');

        $this->artisan('pemesanan:ingatkan-soft-lock')
            ->expectsOutputToContain('1 pengingat soft-lock dikirim.')->assertExitCode(0);

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode])
            ->expectsOutputToContain('Notifikasi 1 (berhasil): diterima')->assertExitCode(0);
        $this->assertSame('Dikonfirmasi', $p->fresh()->status_pemesanan);
    }

    public function test_skenario_soft_lock_lewat_urutan_a_pelepasan_lebih_dulu(): void
    {
        $this->seed(DemoPembayaranSeeder::class);
        $p = $this->demo('soft-lock-lewat');

        $this->artisan('pemesanan:lepas-kedaluwarsa')
            ->expectsOutputToContain('1 pemesanan kedaluwarsa dilepas.')->assertExitCode(0);
        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--dibayar-menit-lalu' => '10'])
            ->expectsOutputToContain('Memakai VA yang sudah ada')
            ->expectsOutputToContain('Notifikasi 1 (berhasil): ditinjau')->assertExitCode(0);

        $this->assertSame(0, $p->fresh()->terbayar());
        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
    }

    public function test_skenario_soft_lock_lewat_urutan_b_pembayaran_lebih_dulu(): void
    {
        $this->seed(DemoPembayaranSeeder::class);
        $p = $this->demo('soft-lock-lewat');

        $this->artisan('pembayaran:simulasi', ['kode' => $p->kode, '--dibayar-menit-lalu' => '10'])
            ->expectsOutputToContain('Memakai VA yang sudah ada')
            ->expectsOutputToContain('Notifikasi 1 (berhasil): diterima')->assertExitCode(0);

        $this->artisan('pemesanan:lepas-kedaluwarsa')
            ->expectsOutputToContain('Tidak ada pemesanan kedaluwarsa.')->assertExitCode(0);

        $this->assertSame('Dikonfirmasi', $p->fresh()->status_pemesanan);
        $this->assertSame(17_500_000, $p->fresh()->terbayar());
    }
}
