<?php

namespace Tests\Feature;

use App\Models\{Admin, KapasitasTanggal, Klien, KonfirmasiPembayaran, Layanan, Pelanggan, Pembayaran, PengajuanReschedule, Pemesanan};
use App\Services\AturanPemesananService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tahap 5B (bagian 2): sisi admin untuk kuota, status soft-lock, dan kapasitas per tanggal.
 *
 * Yang diuji: akses admin terlindungi (tamu dan pelanggan biasa ditolak); status kunci jadwal pada daftar dan detail pesanan
 * (Soft-Lock / Menunggu DP beserta tenggat WIB vs Terkunci Konfirmasi, juga pesanan yang dilepas dan pesanan lama tanpa tenggat) beserta
 * keterisian kuota tanggal acaranya; pelepasan otomatis soft-lock kedaluwarsa saat halaman admin dibuka tanpa menyentuh hard-lock;
 * serta pengaturan kapasitas khusus per tanggal (validasi, batas bawah = pesanan yang sudah menempati tanggal, tanggal ditutup dengan
 * kapasitas 0, reset ke bawaan) dan dampaknya pada sisa kuota, pemesanan pelanggan, form ketersediaan, reschedule admin, dan persetujuan
 * pengajuan reschedule.
 *
 * Pesanan uji berlangsung 45 hari lagi (WIB) kecuali disebut lain; kuota bawaan 3 per tanggal; soft-lock 24 jam.
 */
class KapasitasSoftLockAdminTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;
    private ?Admin $adminAktif = null;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ikes.fonnte_token' => null,
            'ikes.pemesanan.h_min' => 30, 'ikes.pemesanan.h_maks' => 90,
            'ikes.pemesanan.reschedule_h_min' => 30,
            'ikes.pemesanan.maks_per_tanggal' => 3,
            'ikes.pemesanan.soft_lock_jam' => 24,
            'ikes.pemesanan.satu_pemesanan_aktif' => true,
        ]);
    }

    /* ---------- Pembantu ---------- */

    private function admin(): Admin
    {
        return $this->adminAktif ??= Admin::create(['nama' => 'Ike', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']);
    }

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

    /** Pesanan langsung di database. Bawaan: menunggu pembayaran dengan soft-lock yang masih berlaku 5 jam lagi. */
    private function pesanan(?Pelanggan $pel = null, array $o = []): Pemesanan
    {
        $this->urut++;
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        return Pemesanan::create(array_merge([
            // Prefix khusus uji: kode 'IKG-<tahun>-NNN' dipakai Pemesanan::buatKode() saat form dikirim dan akan bentrok (kode unik).
            'kode' => sprintf('UJI-%04d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel?->id,
            'tanggal_acara' => $this->hariKe(45), 'lokasi_acara' => 'Gedung Uji', 'total_biaya' => 10_000_000,
            'status_pemesanan' => 'Menunggu Konfirmasi', 'status_pembayaran' => 'Belum Bayar',
            'soft_lock_sampai' => now()->addHours(5),
        ], $o));
    }

    private function konfirmasi(Pemesanan $p, string $status): KonfirmasiPembayaran
    {
        return KonfirmasiPembayaran::create([
            'pemesanan_id' => $p->id, 'pelanggan_id' => $p->pelanggan_id, 'jenis_pembayaran' => 'DP', 'kanal' => 'Transfer Manual',
            'nominal' => 5_000_000, 'tanggal_bayar' => now('Asia/Jakarta')->toDateString(), 'status' => $status,
        ]);
    }

    private function bayar(Pemesanan $p): Pembayaran
    {
        return Pembayaran::create([
            'pemesanan_id' => $p->id, 'jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai',
            'nominal' => 5_000_000, 'tanggal_bayar' => now('Asia/Jakarta')->toDateString(), 'admin_id' => $this->admin()->id,
        ]);
    }

    private function aturan(): AturanPemesananService
    {
        return app(AturanPemesananService::class);
    }

    /** Format tenggat di detail pesanan (WIB). */
    private function waktuWib($waktu): string
    {
        return $waktu->copy()->timezone('Asia/Jakarta')->translatedFormat('l, j F Y, H:i') . ' WIB';
    }

    /** Format tenggat ringkas di daftar pemesanan (WIB). */
    private function waktuPendek($waktu): string
    {
        return $waktu->copy()->timezone('Asia/Jakarta')->translatedFormat('j M Y, H:i') . ' WIB';
    }

    /** Admin login mengatur kapasitas satu tanggal. */
    private function atur(string $tanggal, mixed $maks, ?string $catatan = null)
    {
        return $this->actingAs($this->admin())->from(route('admin.kapasitas.index'))
            ->post(route('admin.kapasitas.store'), ['tanggal' => $tanggal, 'maks' => $maks, 'catatan' => $catatan]);
    }

    /** Payload form pemesanan pelanggan untuk satu layanan. */
    private function data(Layanan $l, array $o = []): array
    {
        return array_merge([
            'nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-7890',
            'items' => [['layanan_id' => $l->id, 'jumlah' => 1]],
            'tanggal_acara' => $this->hariKe(50), 'lokasi_acara' => 'Gedung Serbaguna Indramayu',
        ], $o);
    }

    /** Kirim form pemesanan; tiap kiriman memakai akun baru agar tidak terkena batas 1 akun = 1 pesanan aktif. */
    private function kirim(array $data)
    {
        return $this->actingAs($this->pelanggan(), 'pelanggan')->post('/pemesanan', $data);
    }

    /** Hitung pesanan yang dibuat lewat form (bukan pembantu pesanan(), yang berkode UJI-). */
    private function jumlahDariForm(): int
    {
        return Pemesanan::where('kode', 'like', 'IKG-%')->count();
    }

    /* =====================================================================
     *  AKSES
     * ===================================================================== */

    public function test_tamu_ditolak_di_halaman_dan_aksi_kapasitas_serta_status_kunci(): void
    {
        $p = $this->pesanan();
        $k = KapasitasTanggal::create(['tanggal' => $this->hariKe(50), 'maks' => 1]);

        $this->get(route('admin.kapasitas.index'))->assertRedirect(route('admin.login'));
        $this->post(route('admin.kapasitas.store'), ['tanggal' => $this->hariKe(52), 'maks' => 5])->assertRedirect(route('admin.login'));
        $this->delete(route('admin.kapasitas.destroy', $k))->assertRedirect(route('admin.login'));
        $this->get(route('admin.pemesanan.index'))->assertRedirect(route('admin.login'));
        $this->get(route('admin.pemesanan.show', $p))->assertRedirect(route('admin.login'));

        $this->assertDatabaseCount('kapasitas_tanggal', 1);
        $this->assertSame(1, (int) $k->fresh()->maks);
    }

    public function test_pelanggan_biasa_ditolak_di_halaman_dan_aksi_kapasitas_serta_status_kunci(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $k = KapasitasTanggal::create(['tanggal' => $this->hariKe(50), 'maks' => 1]);

        // actingAs(..., 'pelanggan') ikut menjadikan 'pelanggan' guard bawaan selama test; kembalikan ke 'web' (guard admin)
        // seperti di aplikasi sungguhan, tempat akun pelanggan tidak pernah dikenali oleh middleware 'auth' admin.
        $this->actingAs($pel, 'pelanggan');
        $this->app['auth']->shouldUse('web');

        $this->get(route('admin.kapasitas.index'))->assertRedirect(route('admin.login'));
        $this->post(route('admin.kapasitas.store'), ['tanggal' => $this->hariKe(52), 'maks' => 5])->assertRedirect(route('admin.login'));
        $this->delete(route('admin.kapasitas.destroy', $k))->assertRedirect(route('admin.login'));
        $this->get(route('admin.pemesanan.index'))->assertRedirect(route('admin.login'));
        $this->get(route('admin.pemesanan.show', $p))->assertRedirect(route('admin.login'));

        $this->assertDatabaseCount('kapasitas_tanggal', 1);
        $this->assertSame(1, (int) $k->fresh()->maks);
    }

    /* =====================================================================
     *  STATUS KUNCI + KUOTA: daftar pemesanan
     * ===================================================================== */

    public function test_daftar_menampilkan_soft_lock_dengan_tenggat_wib_vs_terkunci_konfirmasi_dan_keterisian_kuota(): void
    {
        $tgl = $this->hariKe(45);
        $soft = $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl, 'soft_lock_sampai' => now()->addHours(5)]);
        $konfirmasi = $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl, 'status_pemesanan' => 'Dikonfirmasi', 'status_pembayaran' => 'DP']);
        // Hard-lock lain: bukti transfer menunggu (tanggal berbeda) dan pembayaran tercatat (tanggal berbeda); keduanya tanpa status berubah.
        $denganBukti = $this->pesanan($this->pelanggan(), ['tanggal_acara' => $this->hariKe(46)]);
        $this->konfirmasi($denganBukti, KonfirmasiPembayaran::MENUNGGU);
        $denganBayar = $this->pesanan($this->pelanggan(), ['tanggal_acara' => $this->hariKe(47)]);
        $this->bayar($denganBayar);

        $res = $this->actingAs($this->admin())->get(route('admin.pemesanan.index'))->assertOk()
            ->assertSee($soft->kode)->assertSee($konfirmasi->kode)->assertSee($denganBukti->kode)->assertSee($denganBayar->kode)
            ->assertSee('Kunci Jadwal')->assertSee('Kuota Tanggal')
            ->assertSee('s.d. ' . $this->waktuPendek($soft->fresh()->soft_lock_sampai))
            // Tanggal 45: soft-lock + terkonfirmasi = 2 dari 3 slot; tanggal 46 dan 47: 1 dari 3.
            ->assertSee('2 dari 3 slot')->assertSee('1 dari 3 slot');

        $html = $res->getContent();
        $this->assertSame(1, substr_count($html, '>Soft-Lock / Menunggu DP</span>'));
        $this->assertSame(3, substr_count($html, '>Terkunci Konfirmasi</span>'));
    }

    public function test_daftar_melepas_soft_lock_kedaluwarsa_tetapi_tidak_menyentuh_hard_lock(): void
    {
        $tgl = $this->hariKe(45);
        $kedaluwarsa = $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl, 'soft_lock_sampai' => now()->subMinutes(5)]);
        $denganBukti = $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl, 'soft_lock_sampai' => now()->subMinutes(5)]);
        $this->konfirmasi($denganBukti, KonfirmasiPembayaran::MENUNGGU);

        $this->actingAs($this->admin())->get(route('admin.pemesanan.index'))->assertOk()
            ->assertSee('Dilepas Otomatis')
            ->assertSee('Terkunci Konfirmasi')
            // Setelah pelepasan hanya pesanan dengan bukti yang menempati tanggal ini.
            ->assertSee('1 dari 3 slot');

        $kedaluwarsa->refresh();
        $this->assertSame('Dibatalkan', $kedaluwarsa->status_pemesanan);
        $this->assertSame(Pemesanan::DIBATALKAN_SISTEM, $kedaluwarsa->dibatalkan_oleh);
        $this->assertSame('Menunggu Konfirmasi', $denganBukti->fresh()->status_pemesanan);
        $this->assertSame(1, $this->aturan()->jumlahPadaTanggal($tgl));
    }

    public function test_daftar_menandai_pesanan_batal_dan_pesanan_lama_tanpa_tenggat(): void
    {
        $batal = $this->pesanan($this->pelanggan(), ['status_pemesanan' => 'Dibatalkan', 'dibatalkan_oleh' => 'pelanggan', 'tanggal_acara' => $this->hariKe(46)]);
        $lama = $this->pesanan($this->pelanggan(), ['soft_lock_sampai' => null, 'tanggal_acara' => $this->hariKe(47)]);

        $res = $this->actingAs($this->admin())->get(route('admin.pemesanan.index'))->assertOk()
            ->assertSee($batal->kode)->assertSee($lama->kode)
            ->assertSee('Slot Dilepas')->assertSee('Tanpa Soft-Lock')
            // Pesanan batal tidak menempati kuota; pesanan lama tanpa tenggat tetap menempati 1 slot.
            ->assertSee('0 dari 3 slot')->assertSee('1 dari 3 slot');

        $this->assertStringNotContainsString('>Soft-Lock / Menunggu DP</span>', $res->getContent());
    }

    /* =====================================================================
     *  STATUS KUNCI + KUOTA: detail pesanan
     * ===================================================================== */

    public function test_detail_soft_lock_menampilkan_tenggat_wib_dan_ringkasan_kuota_tanggal(): void
    {
        $tgl = $this->hariKe(45);
        $soft = $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl, 'soft_lock_sampai' => now()->addHours(5)]);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl, 'status_pemesanan' => 'Dikonfirmasi', 'status_pembayaran' => 'DP']);

        $this->actingAs($this->admin())->get(route('admin.pemesanan.show', $soft))->assertOk()
            ->assertSee('id="kunci-jadwal"', false)
            ->assertSee('Kunci Jadwal &amp; Kuota Tanggal', false)
            ->assertSee('Soft-Lock / Menunggu DP')
            ->assertSee('Tenggat bukti DP')
            ->assertSee($this->waktuWib($soft->fresh()->soft_lock_sampai))
            ->assertSee('Sisa waktu')
            ->assertSee(tgl_long($tgl))
            ->assertSee('2 dari 3 slot terpakai')
            ->assertSee('1 slot')
            ->assertSee('Soft-Lock: <strong>1</strong>', false)
            ->assertSee('Terkunci: <strong>1</strong>', false)
            ->assertSee('Atur kapasitas tanggal ini')
            ->assertDontSee('Terkunci Konfirmasi');
    }

    public function test_detail_terkunci_konfirmasi_tanpa_tenggat_untuk_semua_jenis_hard_lock(): void
    {
        $kasus = [
            'dikonfirmasi' => [['status_pemesanan' => 'Dikonfirmasi'], null, 'Pesanan sudah dikonfirmasi.'],
            'selesai' => [['status_pemesanan' => 'Selesai'], null, 'Pesanan sudah selesai.'],
            'dp tercatat' => [['status_pembayaran' => 'DP'], null, 'Pembayaran sudah tercatat.'],
            'bukti menunggu' => [[], fn (Pemesanan $p) => $this->konfirmasi($p, KonfirmasiPembayaran::MENUNGGU), 'Ada pembayaran atau bukti pembayaran'],
            'bukti diterima' => [[], fn (Pemesanan $p) => $this->konfirmasi($p, KonfirmasiPembayaran::DITERIMA), 'Ada pembayaran atau bukti pembayaran'],
            'pembayaran tanpa status' => [[], fn (Pemesanan $p) => $this->bayar($p), 'Ada pembayaran atau bukti pembayaran'],
        ];

        foreach ($kasus as $nama => [$atribut, $siapkan, $keterangan]) {
            $p = $this->pesanan($this->pelanggan(), $atribut);
            if ($siapkan) {
                $siapkan($p);
            }

            $this->actingAs($this->admin())->get(route('admin.pemesanan.show', $p))->assertOk()
                ->assertSee('Terkunci Konfirmasi')
                ->assertSee($keterangan)
                ->assertDontSee('Tenggat bukti DP')
                ->assertDontSee('Soft-Lock / Menunggu DP');
            $this->assertNotSame('Dibatalkan', $p->fresh()->status_pemesanan, "Kasus '{$nama}' tidak boleh dilepas.");
        }
    }

    public function test_detail_bukti_yang_ditolak_tidak_mengunci_pesanan(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $this->konfirmasi($p, KonfirmasiPembayaran::DITOLAK);

        $this->actingAs($this->admin())->get(route('admin.pemesanan.show', $p))->assertOk()
            ->assertSee('Soft-Lock / Menunggu DP')
            ->assertDontSee('Terkunci Konfirmasi');
    }

    public function test_detail_pesanan_dibatalkan_dan_pesanan_lama_tanpa_tenggat(): void
    {
        $oleh = $this->pesanan($this->pelanggan(), ['status_pemesanan' => 'Dibatalkan', 'dibatalkan_oleh' => 'pelanggan']);
        $sistem = $this->pesanan($this->pelanggan(), ['status_pemesanan' => 'Dibatalkan', 'dibatalkan_oleh' => Pemesanan::DIBATALKAN_SISTEM]);
        $lama = $this->pesanan($this->pelanggan(), ['soft_lock_sampai' => null]);

        $this->actingAs($this->admin())->get(route('admin.pemesanan.show', $oleh))->assertOk()
            ->assertSee('Slot Dilepas')->assertSee('tidak lagi menempati slot tanggal')->assertDontSee('Tenggat bukti DP');
        $this->actingAs($this->admin())->get(route('admin.pemesanan.show', $sistem))->assertOk()
            ->assertSee('Dilepas Otomatis')->assertSee('Soft-lock berakhir tanpa pembayaran DP')->assertDontSee('Tenggat bukti DP');
        $this->actingAs($this->admin())->get(route('admin.pemesanan.show', $lama))->assertOk()
            ->assertSee('Tanpa Soft-Lock')->assertSee('tidak dilepas otomatis')->assertDontSee('Tenggat bukti DP');
    }

    public function test_membuka_detail_pesanan_kedaluwarsa_melepasnya_dan_kuota_diperbarui(): void
    {
        $tgl = $this->hariKe(45);
        $p = $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl, 'soft_lock_sampai' => now()->subMinutes(5)]);

        $this->actingAs($this->admin())->get(route('admin.pemesanan.show', $p))->assertOk()
            ->assertSee('Dilepas Otomatis')
            ->assertSee('0 dari 3 slot terpakai')
            ->assertDontSee('Tenggat bukti DP');

        $p->refresh();
        $this->assertSame('Dibatalkan', $p->status_pemesanan);
        $this->assertSame(Pemesanan::DIBATALKAN_SISTEM, $p->dibatalkan_oleh);
        $this->assertSame(3, $this->aturan()->kuotaTersisa($tgl));
    }

    public function test_membuka_detail_pesanan_dengan_bukti_walau_lewat_tenggat_tidak_melepasnya(): void
    {
        $p = $this->pesanan($this->pelanggan(), ['soft_lock_sampai' => now()->subMinutes(5)]);
        $this->konfirmasi($p, KonfirmasiPembayaran::MENUNGGU);

        $this->actingAs($this->admin())->get(route('admin.pemesanan.show', $p))->assertOk()
            ->assertSee('Terkunci Konfirmasi')->assertDontSee('Dilepas Otomatis');

        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);
    }

    /* =====================================================================
     *  KAPASITAS: pengaturan dan dampaknya pada sisa kuota
     * ===================================================================== */

    public function test_admin_mengatur_kapasitas_khusus_dan_sisa_kuota_tanggal_itu_berubah(): void
    {
        $tgl = $this->hariKe(50);
        $lain = $this->hariKe(51);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);
        $this->assertSame(1, $this->aturan()->kuotaTersisa($tgl));

        $this->atur($tgl, 5, 'Musim ramai, tim tambahan siap')
            ->assertRedirect(route('admin.kapasitas.index'))
            ->assertSessionHas('ok')
            ->assertSessionHasNoErrors();

        $k = KapasitasTanggal::sole();
        $this->assertSame($tgl, $k->tanggal->toDateString());
        $this->assertSame(5, (int) $k->maks);
        $this->assertSame('Musim ramai, tim tambahan siap', $k->catatan);
        $this->assertSame($this->admin()->id, (int) $k->diatur_oleh);

        // Sisa kuota tanggal itu mengikuti kapasitas baru; tanggal lain tetap memakai bawaan.
        $this->assertSame(5, $this->aturan()->maksPadaTanggal($tgl));
        $this->assertSame(3, $this->aturan()->kuotaTersisa($tgl));
        $this->assertSame(3, $this->aturan()->maksPadaTanggal($lain));
        $this->assertSame(3, $this->aturan()->kuotaTersisa($lain));
        $this->assertSame(3, $this->aturan()->maksPerTanggal());
        $this->assertNotContains($tgl, $this->aturan()->tanggalPenuhDalamJendela());
    }

    public function test_kapasitas_lebih_besar_dari_bawaan_mengizinkan_pemesanan_pelanggan_melebihi_tiga(): void
    {
        $l = $this->layanan();
        $tgl = $this->hariKe(50);
        foreach (range(1, 3) as $i) {
            $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);
        }

        // Kapasitas bawaan penuh: pemesanan ke-4 ditolak.
        $this->kirim($this->data($l))->assertSessionHasErrors('tanggal_acara');
        $this->assertSame(0, $this->jumlahDariForm());

        $this->atur($tgl, 5)->assertSessionHasNoErrors();

        $this->kirim($this->data($l))->assertRedirect()->assertSessionHasNoErrors();
        $this->kirim($this->data($l))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, $this->aturan()->kuotaTersisa($tgl));

        // Kapasitas khusus (5) pun ada batasnya: ke-6 ditolak dengan pesan memuat angka khusus tersebut.
        $this->kirim($this->data($l))->assertSessionHasErrors('tanggal_acara');
        $this->assertStringContainsString('sudah penuh (maksimal 5 pemesanan per tanggal)', session('errors')->first('tanggal_acara'));
        $this->assertSame(2, $this->jumlahDariForm());
        $this->assertSame(5, Pemesanan::menempatiKuota()->count());
    }

    public function test_kapasitas_lebih_kecil_membuat_tanggal_penuh_di_form_dan_menolak_pemesanan_baru(): void
    {
        $l = $this->layanan();
        $tgl = $this->hariKe(50);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);

        $this->atur($tgl, 1)->assertSessionHasNoErrors();

        $this->assertSame(0, $this->aturan()->kuotaTersisa($tgl));
        $this->assertContains($tgl, $this->aturan()->tanggalPenuhDalamJendela());

        $this->kirim($this->data($l))->assertSessionHasErrors('tanggal_acara');
        $this->assertStringContainsString('sudah penuh (maksimal 1 pemesanan per tanggal)', session('errors')->first('tanggal_acara'));

        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/pemesanan')->assertOk()
            ->assertSee('Tanggal yang sudah penuh: ' . tgl($tgl))
            ->assertSee('Penuh');
    }

    public function test_kapasitas_nol_menutup_tanggal_kosong_untuk_pemesanan_baru(): void
    {
        $l = $this->layanan();
        $tgl = $this->hariKe(52);

        $this->atur($tgl, 0, 'Libur keluarga')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ok');
        $this->assertStringContainsString('ditutup untuk pemesanan baru', session('ok'));

        $this->assertSame(0, $this->aturan()->kuotaTersisa($tgl));
        $this->assertContains($tgl, $this->aturan()->tanggalPenuhDalamJendela());

        $this->kirim($this->data($l, ['tanggal_acara' => $tgl]))->assertSessionHasErrors('tanggal_acara');
        $this->assertStringContainsString('ditutup untuk pemesanan baru', session('errors')->first('tanggal_acara'));
        $this->assertSame(0, Pemesanan::count());

        // Form pelanggan menampilkan tanggal itu sebagai ditutup (walau belum ada pesanan) dan mengunci pilihannya.
        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/pemesanan')->assertOk()
            ->assertSee('id="ketersediaan-tanggal"', false)
            ->assertSee(tgl($tgl))
            ->assertSee('Ditutup')
            ->assertSee('Tanggal yang sudah penuh: ' . tgl($tgl));

        // Tanggal lain tetap bisa dipesan.
        $this->kirim($this->data($l, ['tanggal_acara' => $this->hariKe(53)]))->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_form_pelanggan_menampilkan_sisa_slot_menurut_kapasitas_khusus(): void
    {
        $tgl = $this->hariKe(50);
        $kosong = $this->hariKe(52);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);
        $this->atur($tgl, 5)->assertSessionHasNoErrors();
        $this->atur($kosong, 2)->assertSessionHasNoErrors();

        $this->actingAs($this->pelanggan(), 'pelanggan')->get('/pemesanan')->assertOk()
            ->assertSee('Sisa 3 dari 5 slot')
            ->assertSee('Sisa 2 dari 2 slot')
            ->assertSee(tgl($tgl))
            ->assertSee(tgl($kosong));
    }

    public function test_kapasitas_tidak_boleh_di_bawah_jumlah_pesanan_yang_sudah_menempati_tanggal(): void
    {
        $tgl = $this->hariKe(50);
        foreach (range(1, 3) as $i) {
            $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);
        }

        $this->atur($tgl, 2)->assertRedirect(route('admin.kapasitas.index'))->assertSessionHasErrors('maks');
        $this->assertStringContainsString('sudah ditempati 3 pemesanan', session('errors')->first('maks'));
        $this->atur($tgl, 0)->assertSessionHasErrors('maks');
        $this->assertDatabaseCount('kapasitas_tanggal', 0);

        // Tepat sama dengan jumlah pesanan diperbolehkan (tanggal menjadi penuh / terkunci bagi pemesanan baru).
        $this->atur($tgl, 3)->assertSessionHasNoErrors();
        $this->assertSame(3, (int) KapasitasTanggal::sole()->maks);
    }

    public function test_pesanan_batal_dan_soft_lock_kedaluwarsa_tidak_dihitung_sebagai_penghuni_tanggal(): void
    {
        $tgl = $this->hariKe(50);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl, 'status_pemesanan' => 'Dibatalkan']);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl, 'soft_lock_sampai' => now()->subMinutes(5)]);
        $hidup = $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);

        // Hanya 1 pesanan yang benar-benar menempati tanggal (yang batal dan yang kedaluwarsa tidak), jadi kapasitas 1 boleh.
        $this->atur($tgl, 1)->assertSessionHasNoErrors();

        $this->assertSame(1, (int) KapasitasTanggal::sole()->maks);
        $this->assertSame('Dibatalkan', Pemesanan::where('kode', 'UJI-0002')->value('status_pemesanan'));
        $this->assertSame('Menunggu Konfirmasi', $hidup->fresh()->status_pemesanan);
        $this->assertSame(0, $this->aturan()->kuotaTersisa($tgl));
    }

    public function test_input_kapasitas_divalidasi(): void
    {
        $tgl = $this->hariKe(50);
        $kasus = [
            'tanggal kosong' => [['tanggal' => '', 'maks' => 2], 'tanggal'],
            'format tanggal salah' => [['tanggal' => '20-12-2026', 'maks' => 2], 'tanggal'],
            'tanggal sudah lewat' => [['tanggal' => $this->hariKe(-1), 'maks' => 2], 'tanggal'],
            'kapasitas kosong' => [['tanggal' => $tgl, 'maks' => ''], 'maks'],
            'kapasitas negatif' => [['tanggal' => $tgl, 'maks' => -1], 'maks'],
            'kapasitas pecahan' => [['tanggal' => $tgl, 'maks' => '1.5'], 'maks'],
            'kapasitas bukan angka' => [['tanggal' => $tgl, 'maks' => 'abc'], 'maks'],
            'kapasitas terlalu besar' => [['tanggal' => $tgl, 'maks' => 51], 'maks'],
            'catatan terlalu panjang' => [['tanggal' => $tgl, 'maks' => 2, 'catatan' => str_repeat('c', 256)], 'catatan'],
        ];

        foreach ($kasus as $nama => [$payload, $kolom]) {
            $this->actingAs($this->admin())->from(route('admin.kapasitas.index'))
                ->post(route('admin.kapasitas.store'), $payload)
                ->assertRedirect(route('admin.kapasitas.index'))
                ->assertSessionHasErrors($kolom);
            $this->assertSame(0, KapasitasTanggal::count(), "Kasus '{$nama}' tidak boleh menyimpan apa pun.");
        }

        // Batas atas dan bawah yang sah diterima.
        $this->atur($tgl, 50)->assertSessionHasNoErrors();
        $this->atur($this->hariKe(51), 0)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('kapasitas_tanggal', 2);
    }

    public function test_mengatur_ulang_tanggal_yang_sama_memperbarui_baris_bukan_menambah(): void
    {
        $tgl = $this->hariKe(50);

        $this->atur($tgl, 4, 'Catatan pertama')->assertSessionHasNoErrors();
        $this->atur($tgl, 6, 'Catatan kedua')->assertSessionHasNoErrors();

        $this->assertDatabaseCount('kapasitas_tanggal', 1);
        $k = KapasitasTanggal::sole();
        $this->assertSame(6, (int) $k->maks);
        $this->assertSame('Catatan kedua', $k->catatan);

        $this->atur($tgl, 6)->assertSessionHasNoErrors();
        $this->assertNull(KapasitasTanggal::sole()->catatan);
    }

    public function test_reset_mengembalikan_tanggal_ke_kapasitas_bawaan(): void
    {
        $tgl = $this->hariKe(50);
        $this->atur($tgl, 5)->assertSessionHasNoErrors();
        $k = KapasitasTanggal::sole();
        $this->assertSame(5, $this->aturan()->maksPadaTanggal($tgl));

        $this->actingAs($this->admin())->delete(route('admin.kapasitas.destroy', $k))
            ->assertRedirect(route('admin.kapasitas.index'))
            ->assertSessionHas('ok');

        $this->assertDatabaseCount('kapasitas_tanggal', 0);
        $this->assertSame(3, $this->aturan()->maksPadaTanggal($tgl));
        $this->assertSame(3, $this->aturan()->kuotaTersisa($tgl));

        // Menghapus pengecualian yang tidak ada: 404, tidak ada efek samping.
        $this->actingAs($this->admin())->delete(route('admin.kapasitas.destroy', 9999))->assertNotFound();
    }

    /* =====================================================================
     *  KAPASITAS: berlaku juga untuk reschedule admin dan persetujuan pengajuan
     * ===================================================================== */

    public function test_reschedule_admin_menghormati_kapasitas_khusus_tanggal_tujuan(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $lama = $p->tanggal_acara->toDateString();
        $baru = $this->hariKe(60);
        KapasitasTanggal::create(['tanggal' => $baru, 'maks' => 0]);

        $this->actingAs($this->admin())->from(route('admin.pemesanan.show', $p))
            ->post(route('admin.pemesanan.reschedule', $p), ['tanggal_baru' => $baru, 'alasan' => 'Permintaan klien'])
            ->assertSessionHasErrors('tanggal_baru');
        $this->assertStringContainsString('ditutup untuk pemesanan baru', session('errors')->first('tanggal_baru'));
        $this->assertSame($lama, $p->fresh()->tanggal_acara->toDateString());

        // Kapasitas dibuka kembali: pemindahan berhasil.
        KapasitasTanggal::query()->update(['maks' => 2]);
        $this->actingAs($this->admin())->from(route('admin.pemesanan.show', $p))
            ->post(route('admin.pemesanan.reschedule', $p), ['tanggal_baru' => $baru, 'alasan' => 'Permintaan klien'])
            ->assertSessionHasNoErrors();
        $this->assertSame($baru, $p->fresh()->tanggal_acara->toDateString());
    }

    public function test_persetujuan_pengajuan_reschedule_menghormati_kapasitas_khusus(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lama = $p->tanggal_acara->toDateString();
        $baru = $this->hariKe(60);
        $r = PengajuanReschedule::create([
            'pemesanan_id' => $p->id, 'pelanggan_id' => $pel->id, 'tanggal_lama' => $lama, 'tanggal_baru' => $baru,
            'alasan' => 'Keluarga besar baru dapat hadir.', 'status' => PengajuanReschedule::MENUNGGU,
        ]);
        KapasitasTanggal::create(['tanggal' => $baru, 'maks' => 0]);

        $this->actingAs($this->admin())->from(route('admin.pemesanan.show', $p))
            ->post(route('admin.pemesanan.pengajuan-reschedule.setujui', [$p, $r]))
            ->assertSessionHasErrors('pengajuan');
        $this->assertStringContainsString('ditutup untuk pemesanan baru', session('errors')->first('pengajuan'));
        $this->assertSame(PengajuanReschedule::MENUNGGU, $r->fresh()->status);
        $this->assertSame($lama, $p->fresh()->tanggal_acara->toDateString());

        // Panel pengajuan memakai kapasitas khusus tanggal yang diminta (bukan angka bawaan) untuk menjelaskan kuotanya.
        $this->actingAs($this->admin())->get(route('admin.pemesanan.show', $p))->assertOk()
            ->assertSee('Penuh (0 dari 0 terpakai)');
    }

    /* =====================================================================
     *  KAPASITAS: tampilan admin
     * ===================================================================== */

    public function test_halaman_kapasitas_menampilkan_keterisian_per_tanggal_dan_rinciannya(): void
    {
        $tgl = $this->hariKe(45);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);   // soft-lock aktif
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl, 'status_pemesanan' => 'Dikonfirmasi', 'status_pembayaran' => 'DP']);   // terkunci
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl, 'status_pemesanan' => 'Dibatalkan']);   // tidak dihitung
        KapasitasTanggal::create(['tanggal' => $this->hariKe(70), 'maks' => 0, 'catatan' => 'Libur panjang']);
        KapasitasTanggal::create(['tanggal' => $this->hariKe(-3), 'maks' => 9, 'catatan' => 'Catatan tanggal lampau']);   // sudah lewat: tidak ditampilkan

        $res = $this->actingAs($this->admin())->get(route('admin.kapasitas.index'))->assertOk()
            ->assertSee('Keterisian Kuota per Tanggal')
            ->assertSee(tgl_long($tgl))
            ->assertSee(tgl_long($this->hariKe(70)))
            ->assertSee('Libur panjang')
            ->assertSee('Ditutup')
            ->assertSee('Khusus')
            ->assertSee('Atur Kapasitas Tanggal')
            ->assertSee('name="_token"', false)
            ->assertSee(route('admin.kapasitas.index', ['tanggal' => $tgl]) . '#form-kapasitas', false)
            ->assertDontSee('Catatan tanggal lampau');

        $baris = collect($res->viewData('keterisian'))->keyBy(fn ($r) => $r['tanggal']->toDateString());
        $this->assertSame(3, $baris[$tgl]['maks']);
        $this->assertSame(2, $baris[$tgl]['terpakai']);
        $this->assertSame(1, $baris[$tgl]['sisa']);
        $this->assertSame(1, $baris[$tgl]['soft_lock']);
        $this->assertSame(1, $baris[$tgl]['terkunci']);
        $this->assertSame(0, $baris[$tgl]['lainnya']);
        $this->assertNull($baris[$tgl]['khusus']);
        $this->assertSame(0, $baris[$this->hariKe(70)]['maks']);
        $this->assertSame(0, $baris[$this->hariKe(70)]['sisa']);
        $this->assertFalse($baris->has($this->hariKe(-3)));
    }

    public function test_halaman_kapasitas_melepas_soft_lock_kedaluwarsa_sebelum_menghitung(): void
    {
        $tgl = $this->hariKe(45);
        $p = $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl, 'soft_lock_sampai' => now()->subMinutes(5)]);

        $res = $this->actingAs($this->admin())->get(route('admin.kapasitas.index'))->assertOk();

        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
        $this->assertSame([], $res->viewData('keterisian'));   // tidak ada pesanan yang masih menempati tanggal mendatang
    }

    public function test_form_kapasitas_terisi_dari_tautan_atur_dan_mengabaikan_tanggal_tidak_valid(): void
    {
        $tgl = $this->hariKe(50);
        KapasitasTanggal::create(['tanggal' => $tgl, 'maks' => 7, 'catatan' => 'Acara besar']);

        $this->actingAs($this->admin())->get(route('admin.kapasitas.index', ['tanggal' => $tgl]))->assertOk()
            ->assertSee('value="' . $tgl . '"', false)
            ->assertSee('value="7"', false)
            ->assertSee('value="Acara besar"', false);

        $this->actingAs($this->admin())->get(route('admin.kapasitas.index', ['tanggal' => '<script>x</script>']))->assertOk()
            ->assertDontSee('<script>x</script>', false)
            ->assertSee('value="3"', false);
    }

    public function test_catatan_kapasitas_selalu_di_escape(): void
    {
        $catatan = '<script>alert("x")</script> Musim ramai';
        $tgl = $this->hariKe(50);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);
        $this->atur($tgl, 5, $catatan)->assertSessionHasNoErrors();

        $this->actingAs($this->admin())->get(route('admin.kapasitas.index'))->assertOk()
            ->assertSee(e($catatan), false)
            ->assertDontSee('<script>alert("x")</script>', false);

        $p = Pemesanan::where('kode', 'UJI-0001')->firstOrFail();
        $this->actingAs($this->admin())->get(route('admin.pemesanan.show', $p))->assertOk()
            ->assertSee(e($catatan), false)
            ->assertDontSee('<script>alert("x")</script>', false);
    }

    public function test_kapasitas_khusus_tampil_di_detail_dan_daftar_pemesanan(): void
    {
        $tgl = $this->hariKe(50);
        $a = $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tgl]);
        $this->atur($tgl, 5, 'Tim tambahan')->assertSessionHasNoErrors();

        $this->actingAs($this->admin())->get(route('admin.pemesanan.show', $a))->assertOk()
            ->assertSee('2 dari 5 slot terpakai')
            ->assertSee('3 slot')
            ->assertSee('Kapasitas bawaan 3 slot, diubah admin untuk tanggal ini.')
            ->assertSee('Catatan: Tim tambahan');

        $this->actingAs($this->admin())->get(route('admin.pemesanan.index'))->assertOk()
            ->assertSee('2 dari 5 slot')
            ->assertSee('Khusus');
    }

    public function test_daftar_pemesanan_menandai_tanggal_penuh_atau_ditutup(): void
    {
        $penuh = $this->hariKe(50);
        $tutup = $this->hariKe(51);
        foreach (range(1, 3) as $i) {
            $this->pesanan($this->pelanggan(), ['tanggal_acara' => $penuh]);
        }
        // Tanggal yang sudah ditempati lalu ditutup (kapasitas = jumlah pesanan) tampil penuh; pesanan dibuat sebelum tanggal ditutup.
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $tutup]);
        $this->atur($tutup, 1)->assertSessionHasNoErrors();

        $res = $this->actingAs($this->admin())->get(route('admin.pemesanan.index'))->assertOk()
            ->assertSee('3 dari 3 slot')
            ->assertSee('1 dari 1 slot');
        $this->assertGreaterThanOrEqual(2, substr_count($res->getContent(), '>Penuh</span>'));
        $this->assertSame(0, $this->aturan()->kuotaTersisa($tutup));
    }

    /* =====================================================================
     *  SERVICE: ringkasan kuota
     * ===================================================================== */

    public function test_ringkasan_kuota_menggabungkan_pesanan_dan_kapasitas_khusus_per_tanggal(): void
    {
        $a = $this->hariKe(45);
        $b = $this->hariKe(46);
        $kosong = $this->hariKe(47);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $a]);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $a, 'status_pemesanan' => 'Dibatalkan']);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $b]);
        $this->pesanan($this->pelanggan(), ['tanggal_acara' => $b]);
        KapasitasTanggal::create(['tanggal' => $b, 'maks' => 4]);

        $r = $this->aturan()->ringkasanKuota([$a, $b, $kosong, $a, null]);

        $this->assertSame(['terpakai' => 1, 'maks' => 3, 'sisa' => 2, 'khusus' => false], $r[$a]);
        $this->assertSame(['terpakai' => 2, 'maks' => 4, 'sisa' => 2, 'khusus' => true], $r[$b]);
        $this->assertSame(['terpakai' => 0, 'maks' => 3, 'sisa' => 3, 'khusus' => false], $r[$kosong]);
        $this->assertCount(3, $r);
        $this->assertSame([], $this->aturan()->ringkasanKuota([]));
    }
}
