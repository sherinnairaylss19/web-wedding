<?php

namespace Tests\Feature;

use App\Models\{Admin, KonfirmasiPembayaran, Klien, Layanan, Pelanggan, Pembayaran, Pemesanan};
use App\Services\{AturanPemesananService, PelepasanKedaluwarsaService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tahap 5B (bagian 1): kapasitas harian, soft-lock slot tanggal, hard-lock, dan auto-release di sisi client.
 *
 * Yang diuji: pemesanan baru menyimpan tenggat soft-lock dan menempati kuota (penuh = ditolak), pesanan belum bayar yang lewat tenggat
 * dilepas otomatis (lewat perintah artisan, saat cek kuota, dan saat halaman status dibuka) sehingga kuota kembali terbuka, pesanan
 * yang sudah punya bukti/pembayaran atau berstatus Dikonfirmasi tidak pernah dilepas, serta tampilan ketersediaan tanggal di form dan
 * tenggat soft-lock (WIB) di halaman status pelanggan.
 */
class KapasitasSoftLockClientTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ikes.fonnte_token' => null,
            'ikes.pemesanan.h_min' => 30, 'ikes.pemesanan.h_maks' => 90,
            'ikes.pemesanan.maks_per_tanggal' => 3,
            'ikes.pemesanan.soft_lock_jam' => 24,
            'ikes.pemesanan.satu_pemesanan_aktif' => true,
        ]);
    }

    /* ---------- Pembantu ---------- */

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
        return Layanan::create(['nama' => 'Wedding Lengkap', 'kategori' => 'Wedding', 'deskripsi' => 'Paket uji', 'harga' => 10_000_000]);
    }

    /** Tanggal 'Y-m-d' N hari dari hari ini menurut WIB. */
    private function hariKe(int $n): string
    {
        return now('Asia/Jakarta')->addDays($n)->toDateString();
    }

    /** Pesanan langsung di database. Bawaan: menunggu pembayaran, soft-lock sudah LEWAT 5 menit lalu. */
    private function pesanan(?Pelanggan $pel = null, array $o = []): Pemesanan
    {
        $this->urut++;
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        return Pemesanan::create(array_merge([
            // Prefix khusus uji: kode 'IKG-<tahun>-NNN' dipakai Pemesanan::buatKode() saat form dikirim dan akan bentrok (kode unik).
            'kode' => sprintf('UJI-%04d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel?->id,
            'tanggal_acara' => $this->hariKe(45), 'lokasi_acara' => 'Gedung Uji', 'total_biaya' => 10_000_000,
            'status_pemesanan' => 'Menunggu Konfirmasi', 'status_pembayaran' => 'Belum Bayar',
            'soft_lock_sampai' => now()->subMinutes(5),
        ], $o));
    }

    /** Payload form pemesanan untuk satu layanan. */
    private function data(Layanan $l, array $o = []): array
    {
        return array_merge([
            'nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-7890',
            'items' => [['layanan_id' => $l->id, 'jumlah' => 1]],
            'tanggal_acara' => $this->hariKe(45), 'lokasi_acara' => 'Gedung Serbaguna Indramayu',
        ], $o);
    }

    /** Kirim form pemesanan; tiap kiriman memakai akun baru agar tidak terkena batas 1 akun = 1 pesanan aktif. */
    private function kirim(array $data, ?Pelanggan $pel = null)
    {
        return $this->actingAs($pel ?? $this->pelanggan(), 'pelanggan')->post('/pemesanan', $data);
    }

    private function konfirmasi(Pemesanan $p, string $status): KonfirmasiPembayaran
    {
        return KonfirmasiPembayaran::create([
            'pemesanan_id' => $p->id, 'pelanggan_id' => $p->pelanggan_id, 'jenis_pembayaran' => 'DP', 'kanal' => 'Transfer Manual',
            'nominal' => 5_000_000, 'tanggal_bayar' => now('Asia/Jakarta')->toDateString(), 'status' => $status,
        ]);
    }

    private function aturan(): AturanPemesananService
    {
        return app(AturanPemesananService::class);
    }

    private function waktuWib($waktu): string
    {
        return $waktu->copy()->timezone('Asia/Jakarta')->translatedFormat('l, j F Y, H:i') . ' WIB';
    }

    /* =====================================================================
     *  SOFT-LOCK SAAT PESANAN DIBUAT
     * ===================================================================== */

    public function test_pesanan_baru_menyimpan_tenggat_soft_lock_sesuai_konfigurasi(): void
    {
        config(['ikes.pemesanan.soft_lock_jam' => 12]);

        $this->kirim($this->data($this->layanan()))->assertSessionHasNoErrors();

        $p = Pemesanan::firstOrFail();
        $this->assertNotNull($p->soft_lock_sampai);
        $this->assertEqualsWithDelta(now()->addHours(12)->timestamp, $p->soft_lock_sampai->timestamp, 120);
        $this->assertSame('Menunggu Konfirmasi', $p->status_pemesanan);
    }

    public function test_soft_lock_dimatikan_bila_jam_nol(): void
    {
        config(['ikes.pemesanan.soft_lock_jam' => 0]);

        $this->kirim($this->data($this->layanan()))->assertSessionHasNoErrors();

        $this->assertNull(Pemesanan::firstOrFail()->soft_lock_sampai);
    }

    public function test_pesanan_belum_bayar_menempati_kuota_dan_pemesanan_tambahan_ditolak_bila_penuh(): void
    {
        $l = $this->layanan();
        $tgl = $this->hariKe(45);

        foreach (range(1, 3) as $i) {
            $this->kirim($this->data($l))->assertSessionHasNoErrors();
        }
        $this->assertSame(3, Pemesanan::count());
        $this->assertSame(0, $this->aturan()->kuotaTersisa($tgl));
        $this->assertContains($tgl, $this->aturan()->tanggalPenuhDalamJendela());

        // Ketiganya masih menunggu pembayaran (dalam soft-lock yang belum lewat) tetapi tetap memegang slot.
        $this->kirim($this->data($l))->assertSessionHasErrors('tanggal_acara');
        $this->assertSame(3, Pemesanan::count());

        // Tanggal lain tetap bisa dipesan.
        $this->kirim($this->data($l, ['tanggal_acara' => $this->hariKe(46)]))->assertSessionHasNoErrors();
        $this->assertSame(4, Pemesanan::count());
    }

    /* =====================================================================
     *  AUTO-RELEASE
     * ===================================================================== */

    public function test_perintah_artisan_melepas_pesanan_kedaluwarsa_dan_kuota_kembali_terbuka(): void
    {
        $l = $this->layanan();
        $tgl = $this->hariKe(45);
        $ids = collect(range(1, 3))->map(fn () => $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl])->id);
        // Sebelum dilepas, ketiganya memegang slot (jumlahPadaTanggal tidak memicu pelepasan).
        $this->assertSame(3, $this->aturan()->jumlahPadaTanggal($tgl));

        $this->artisan('pemesanan:lepas-kedaluwarsa')->expectsOutputToContain('3 pemesanan kedaluwarsa dilepas')->assertExitCode(0);

        foreach (Pemesanan::whereIn('id', $ids)->get() as $p) {
            $this->assertSame('Dibatalkan', $p->status_pemesanan);
            $this->assertSame(Pemesanan::DIBATALKAN_SISTEM, $p->dibatalkan_oleh);
            $this->assertStringContainsString('batas waktu pembayaran DP terlewati', $p->alasan_batal);
            $this->assertNotNull($p->dibatalkan_pada);
            $this->assertNull($p->dana_batal);
        }
        $this->assertSame(3, $this->aturan()->kuotaTersisa($tgl));
        $this->assertNotContains($tgl, $this->aturan()->tanggalPenuhDalamJendela());

        // Kuota benar-benar terbuka: pemesanan baru pada tanggal itu diterima.
        $this->kirim($this->data($l))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, Pemesanan::menempatiKuota()->count());

        // Dijalankan lagi: tidak ada yang tersisa untuk dilepas.
        $this->artisan('pemesanan:lepas-kedaluwarsa')->expectsOutputToContain('Tidak ada pemesanan kedaluwarsa')->assertExitCode(0);
    }

    public function test_pengecekan_kuota_melepas_slot_kedaluwarsa_tanpa_menunggu_scheduler(): void
    {
        $l = $this->layanan();
        $tgl = $this->hariKe(45);
        foreach (range(1, 3) as $i) {
            $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);   // penuh, tetapi semuanya sudah kedaluwarsa
        }

        // Pemesanan baru langsung diterima: pastikanKuotaTersedia() melepas slot kedaluwarsa lebih dulu.
        $this->kirim($this->data($l))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(3, Pemesanan::where('status_pemesanan', 'Dibatalkan')->count());
        $this->assertSame(1, $this->aturan()->jumlahPadaTanggal($tgl));
    }

    public function test_tampilan_ketersediaan_form_tidak_menghitung_slot_kedaluwarsa(): void
    {
        $tgl = $this->hariKe(47);
        foreach (range(1, 3) as $i) {
            $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);
        }

        $this->assertNotContains($tgl, $this->aturan()->tanggalPenuhDalamJendela());
        $this->assertSame([], $this->aturan()->kuotaTerpakaiDalamJendela());
    }

    public function test_pesanan_yang_belum_lewat_tenggat_tidak_dilepas(): void
    {
        $p = $this->pesanan($this->pelanggan(), ['soft_lock_sampai' => now()->addHour()]);

        $this->assertSame(0, app(PelepasanKedaluwarsaService::class)->lepasSemua());

        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);
    }

    public function test_pesanan_tanpa_tenggat_pesanan_lama_tidak_pernah_dilepas(): void
    {
        $p = $this->pesanan($this->pelanggan(), ['soft_lock_sampai' => null]);

        $this->assertSame(0, app(PelepasanKedaluwarsaService::class)->lepasSemua());

        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);
    }

    /* =====================================================================
     *  HARD-LOCK
     * ===================================================================== */

    public function test_pesanan_dengan_bukti_menunggu_atau_diterima_tidak_dilepas_walau_lewat_tenggat(): void
    {
        $menunggu = $this->pesanan($this->pelanggan());
        $this->konfirmasi($menunggu, KonfirmasiPembayaran::MENUNGGU);
        $diterima = $this->pesanan($this->pelanggan());
        $this->konfirmasi($diterima, KonfirmasiPembayaran::DITERIMA);

        $this->assertSame(0, app(PelepasanKedaluwarsaService::class)->lepasSemua());
        $this->artisan('pemesanan:lepas-kedaluwarsa')->assertExitCode(0);

        $this->assertSame('Menunggu Konfirmasi', $menunggu->fresh()->status_pemesanan);
        $this->assertSame('Menunggu Konfirmasi', $diterima->fresh()->status_pemesanan);
        $this->assertTrue($menunggu->fresh()->terkunciKeras());
    }

    public function test_pesanan_yang_sudah_punya_pembayaran_dp_tidak_dilepas(): void
    {
        $admin = Admin::create(['nama' => 'Admin', 'email' => 'admin@ikes.test', 'password' => bcrypt('rahasia123')]);
        $p = $this->pesanan($this->pelanggan(), ['status_pembayaran' => 'DP']);
        Pembayaran::create([
            'pemesanan_id' => $p->id, 'jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai',
            'nominal' => 5_000_000, 'tanggal_bayar' => now('Asia/Jakarta')->toDateString(), 'admin_id' => $admin->id,
        ]);
        // Pembayaran tercatat tetapi status belum diperbarui (data tidak sinkron): keberadaan pembayaran saja sudah mengunci.
        $tanpaStatus = $this->pesanan($this->pelanggan());
        Pembayaran::create([
            'pemesanan_id' => $tanpaStatus->id, 'jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai',
            'nominal' => 5_000_000, 'tanggal_bayar' => now('Asia/Jakarta')->toDateString(), 'admin_id' => $admin->id,
        ]);

        $this->assertSame(0, app(PelepasanKedaluwarsaService::class)->lepasSemua());

        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);
        $this->assertSame('Menunggu Konfirmasi', $tanpaStatus->fresh()->status_pemesanan);
    }

    public function test_pesanan_dikonfirmasi_tidak_dilepas_walau_lewat_tenggat(): void
    {
        $p = $this->pesanan($this->pelanggan(), ['status_pemesanan' => 'Dikonfirmasi']);

        $this->assertSame(0, app(PelepasanKedaluwarsaService::class)->lepasSemua());

        $p->refresh();
        $this->assertSame('Dikonfirmasi', $p->status_pemesanan);
        $this->assertNull($p->dibatalkan_oleh);
    }

    public function test_bukti_yang_ditolak_admin_tidak_mengunci_pesanan(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->konfirmasi($p, KonfirmasiPembayaran::DITOLAK);

        $this->assertSame(1, app(PelepasanKedaluwarsaService::class)->lepasSemua());

        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
    }

    public function test_pesanan_selesai_atau_sudah_dibatalkan_tidak_disentuh(): void
    {
        $selesai = $this->pesanan($this->pelanggan(), ['status_pemesanan' => 'Selesai']);
        $batal = $this->pesanan($this->pelanggan(), ['status_pemesanan' => 'Dibatalkan', 'alasan_batal' => 'Alasan asli pelanggan.', 'dibatalkan_oleh' => 'pelanggan']);

        $this->assertSame(0, app(PelepasanKedaluwarsaService::class)->lepasSemua());

        $this->assertSame('Selesai', $selesai->fresh()->status_pemesanan);
        $this->assertSame('Alasan asli pelanggan.', $batal->fresh()->alasan_batal);
        $this->assertSame('pelanggan', $batal->fresh()->dibatalkan_oleh);
    }

    /* =====================================================================
     *  TAMPILAN: form pemesanan
     * ===================================================================== */

    public function test_form_menampilkan_ketersediaan_tanggal_dan_banner_soft_lock(): void
    {
        $sisa = $this->hariKe(45);
        $penuh = $this->hariKe(46);
        foreach (range(1, 2) as $i) {
            $this->pesanan($this->pelanggan(), ['tanggal_acara' => $sisa, 'soft_lock_sampai' => now()->addHours(5)]);
        }
        foreach (range(1, 3) as $i) {
            $this->pesanan($this->pelanggan(), ['tanggal_acara' => $penuh, 'soft_lock_sampai' => now()->addHours(5)]);
        }

        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/pemesanan')->assertOk()
            ->assertSee('Lihat ketersediaan tanggal')
            ->assertSee('id="ketersediaan-tanggal"', false)
            ->assertSee('id="tglSisa"', false)
            ->assertSee(tgl($sisa))
            ->assertSee('Sisa 1 dari 3 slot')
            ->assertSee(tgl($penuh))
            ->assertSee('Penuh')
            ->assertSee('Tanggal yang sudah penuh: ' . tgl($penuh))
            ->assertSee('dikunci sementara selama')
            ->assertSee('24 jam');
    }

    public function test_form_tanpa_soft_lock_tidak_menampilkan_banner_masa_kunci(): void
    {
        config(['ikes.pemesanan.soft_lock_jam' => 0]);

        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/pemesanan')->assertOk()
            ->assertDontSee('dikunci sementara selama')
            ->assertDontSee('id="ketersediaan-tanggal"', false);   // belum ada pesanan: daftar ketersediaan tidak tampil
    }

    /* =====================================================================
     *  TAMPILAN: halaman status pesanan
     * ===================================================================== */

    public function test_status_menampilkan_tenggat_soft_lock_dalam_wib(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['soft_lock_sampai' => now()->addHours(10)]);
        $waktu = $this->waktuWib($p->fresh()->soft_lock_sampai);

        $this->actingAs($pel, 'pelanggan')->get(route('pemesanan.status', $p))->assertOk()
            ->assertSee('id="batas-bayar-dp"', false)
            ->assertSee('Slot Tanggal Dikunci Sementara')
            ->assertSee($waktu)
            ->assertSee('dibatalkan otomatis dan slot tanggal dilepas')
            ->assertSee('Kirim bukti pembayaran DP')
            ->assertDontSee('Pesanan ini telah dibatalkan');
        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);
    }

    public function test_status_tidak_menampilkan_tenggat_bila_bukti_sudah_dikirim_atau_dikonfirmasi(): void
    {
        $pel = $this->pelanggan();
        $denganBukti = $this->pesanan($pel, ['soft_lock_sampai' => now()->addHours(10)]);
        $this->konfirmasi($denganBukti, KonfirmasiPembayaran::MENUNGGU);

        $this->actingAs($pel, 'pelanggan')->get(route('pemesanan.status', $denganBukti))->assertOk()
            ->assertDontSee('id="batas-bayar-dp"', false)
            ->assertDontSee('Slot Tanggal Dikunci Sementara');

        $pel2 = $this->pelanggan();
        $dikonfirmasi = $this->pesanan($pel2, ['status_pemesanan' => 'Dikonfirmasi', 'soft_lock_sampai' => now()->addHours(10)]);

        $this->actingAs($pel2, 'pelanggan')->get(route('pemesanan.status', $dikonfirmasi))->assertOk()
            ->assertDontSee('id="batas-bayar-dp"', false);
    }

    public function test_status_tanpa_tenggat_pesanan_lama_tidak_menampilkan_kartu_soft_lock(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['soft_lock_sampai' => null]);

        $this->actingAs($pel, 'pelanggan')->get(route('pemesanan.status', $p))->assertOk()
            ->assertDontSee('id="batas-bayar-dp"', false);
    }

    public function test_membuka_status_pesanan_kedaluwarsa_melepasnya_dan_menjelaskan_pembatalan_otomatis(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);   // tenggat sudah lewat, belum ada pembayaran/bukti

        $this->actingAs($pel, 'pelanggan')->get(route('pemesanan.status', $p))->assertOk()
            ->assertSee('Pesanan ini telah dibatalkan otomatis karena batas waktu pembayaran DP terlewati')
            ->assertSee('Dibatalkan otomatis: batas waktu pembayaran DP terlewati tanpa bukti pembayaran')
            ->assertSee('Waktu pembatalan')
            ->assertDontSee('atas permintaan Anda')
            ->assertDontSee('id="batas-bayar-dp"', false)
            ->assertDontSee('id="formBatal"', false);

        $p->refresh();
        $this->assertSame('Dibatalkan', $p->status_pemesanan);
        $this->assertSame(Pemesanan::DIBATALKAN_SISTEM, $p->dibatalkan_oleh);
        $this->assertSame(3, $this->aturan()->kuotaTersisa($p->tanggal_acara->toDateString()));
    }

    public function test_status_pesanan_akun_lain_tetap_403_dan_tidak_dilepas(): void
    {
        $pemilik = $this->pelanggan();
        $p = $this->pesanan($pemilik);

        $this->actingAs($this->pelanggan(), 'pelanggan')->get(route('pemesanan.status', $p))->assertForbidden();

        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);
    }
}
