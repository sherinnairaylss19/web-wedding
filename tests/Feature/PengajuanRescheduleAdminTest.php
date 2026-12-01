<?php

namespace Tests\Feature;

use App\Models\{Admin, Klien, Pelanggan, PengajuanReschedule, Pemesanan, RiwayatReschedule};
use App\Services\PengajuanRescheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Tahap 5C-admin: admin menyetujui atau menolak pengajuan reschedule dari pelanggan
 * (Admin\PengajuanRescheduleController + PengajuanRescheduleService::setujui()/tolak()), dan hasilnya tampil di halaman status pelanggan.
 *
 * Yang diuji: persetujuan (status, pemroses, tanggal acara pindah, riwayat tanggal tercatat, batas pelunasan ikut bergeser) beserta
 * penolakan aturan (kuota penuh, pesanan selesai/batal, tanggal lewat/sama); penolakan (alasan wajib, tanggal acara tetap); aksi ganda
 * (sudah disetujui/ditolak tidak bisa diproses ulang, termasuk model basi di memori); perlindungan akses (tamu dan pelanggan biasa
 * ditolak, pengajuan harus milik pesanan di URL); tampilan panel admin, antrean di daftar pemesanan, dan halaman status pelanggan.
 *
 * Pesanan uji berlangsung 45 hari lagi (WIB); tanggal baru bawaan 60 hari lagi. Kuota 3 per tanggal.
 */
class PengajuanRescheduleAdminTest extends TestCase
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
            'ikes.pemesanan.reschedule_h_min' => 30, 'ikes.pemesanan.maks_per_tanggal' => 3,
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

    /** Tanggal 'Y-m-d' N hari dari hari ini menurut WIB. */
    private function hariKe(int $n): string
    {
        return now('Asia/Jakarta')->addDays($n)->toDateString();
    }

    /** $pel null = pesanan lama tanpa akun (dipakai untuk mengisi kuota tanggal). */
    private function pesanan(?Pelanggan $pel, array $o = []): Pemesanan
    {
        $this->urut++;
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        return Pemesanan::create(array_merge([
            'kode' => sprintf('IKG-2026-%03d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel?->id,
            'tanggal_acara' => $this->hariKe(45), 'lokasi_acara' => 'Gedung Uji',
            'total_biaya' => 10_000_000, 'status_pemesanan' => 'Menunggu Konfirmasi',
        ], $o));
    }

    /** Pengajuan langsung lewat model; tanggal_lama mengikuti tanggal acara pesanan saat ini. */
    private function pengajuan(Pemesanan $p, ?Pelanggan $pel, array $o = []): PengajuanReschedule
    {
        return PengajuanReschedule::create(array_merge([
            'pemesanan_id' => $p->id, 'pelanggan_id' => $pel?->id,
            'tanggal_lama' => $p->tanggal_acara->toDateString(), 'tanggal_baru' => $this->hariKe(60),
            'alasan' => 'Keluarga besar baru dapat hadir pada tanggal tersebut.', 'status' => PengajuanReschedule::MENUNGGU,
        ], $o));
    }

    private function urlShow(Pemesanan $p): string
    {
        return route('admin.pemesanan.show', $p);
    }

    private function urlSetujui(Pemesanan $p, PengajuanReschedule $r): string
    {
        return route('admin.pemesanan.pengajuan-reschedule.setujui', [$p, $r]);
    }

    private function urlTolak(Pemesanan $p, PengajuanReschedule $r): string
    {
        return route('admin.pemesanan.pengajuan-reschedule.tolak', [$p, $r]);
    }

    private function urlStatus(Pemesanan $p): string
    {
        return route('pemesanan.status', $p);
    }

    /** Admin login dan datang dari halaman detail pesanan (agar redirect galat kembali ke sana). */
    private function sebagaiAdmin(Pemesanan $p)
    {
        return $this->actingAs($this->admin())->from($this->urlShow($p));
    }

    private function setujui(Pemesanan $p, PengajuanReschedule $r, array $o = [])
    {
        return $this->sebagaiAdmin($p)->post($this->urlSetujui($p, $r), $o);
    }

    private function tolak(Pemesanan $p, PengajuanReschedule $r, array $o = [])
    {
        return $this->sebagaiAdmin($p)->post($this->urlTolak($p, $r), $o);
    }

    /* =====================================================================
     *  SETUJUI
     * ===================================================================== */

    public function test_admin_menyetujui_memperbarui_status_pengajuan_dan_tanggal_acara_pesanan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lama = $p->tanggal_acara->toDateString();
        $baru = $this->hariKe(60);
        $r = $this->pengajuan($p, $pel, ['tanggal_baru' => $baru]);

        $this->setujui($p, $r, ['catatan_admin' => 'Tanggal baru sudah kami amankan.'])
            ->assertRedirect($this->urlShow($p) . '#pengajuan-reschedule')
            ->assertSessionHas('ok')
            ->assertSessionHasNoErrors();

        $r->refresh();
        $this->assertSame(PengajuanReschedule::DISETUJUI, $r->status);
        $this->assertSame($this->admin()->id, (int) $r->diproses_oleh);
        $this->assertNotNull($r->diproses_pada);
        $this->assertSame('Tanggal baru sudah kami amankan.', $r->catatan_admin);
        // Isi permintaan tidak berubah; tanggal_lama tetap beku pada tanggal saat pengajuan dibuat.
        $this->assertSame($lama, $r->tanggal_lama->toDateString());
        $this->assertSame($baru, $r->tanggal_baru->toDateString());

        $p->refresh();
        $this->assertSame($baru, $p->tanggal_acara->toDateString());
        // Batas pelunasan dihitung dari tanggal acara, jadi ikut bergeser otomatis.
        $this->assertSame(Carbon::parse($baru)->subDays((int) config('ikes.pelunasan_hari'))->toDateString(), $p->batasPelunasan()->toDateString());
    }

    public function test_persetujuan_mencatat_riwayat_perubahan_tanggal_yang_sama_dengan_reschedule_admin(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lama = $p->tanggal_acara->toDateString();
        $baru = $this->hariKe(60);
        $r = $this->pengajuan($p, $pel, ['tanggal_baru' => $baru, 'alasan' => 'Gedung baru kosong di tanggal ini.']);

        $this->setujui($p, $r)->assertSessionHasNoErrors();

        $h = RiwayatReschedule::sole();
        $this->assertSame($p->id, (int) $h->pemesanan_id);
        $this->assertSame($this->admin()->id, (int) $h->admin_id);
        $this->assertSame($lama, $h->tanggal_lama->toDateString());
        $this->assertSame($baru, $h->tanggal_baru->toDateString());
        $this->assertSame('Pengajuan pelanggan: Gedung baru kosong di tanggal ini.', $h->alasan);

        // Muncul di panel admin (Riwayat Perubahan Tanggal).
        $this->actingAs($this->admin())->get($this->urlShow($p))->assertOk()
            ->assertSee('Riwayat Perubahan Tanggal')
            ->assertSee('Pengajuan pelanggan: Gedung baru kosong di tanggal ini.');
    }

    public function test_alasan_pelanggan_yang_panjang_dipotong_agar_muat_di_kolom_riwayat(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        // Alasan pengajuan boleh sampai 500 karakter, sedangkan kolom riwayat_reschedule.alasan hanya 255.
        $r = $this->pengajuan($p, $pel, ['alasan' => str_repeat('a', 500)]);

        $this->setujui($p, $r)->assertSessionHasNoErrors();

        $alasan = RiwayatReschedule::sole()->alasan;
        $this->assertLessThanOrEqual(255, mb_strlen($alasan));
        $this->assertStringStartsWith('Pengajuan pelanggan: aaa', $alasan);
        $this->assertSame(PengajuanReschedule::DISETUJUI, $r->fresh()->status);
    }

    public function test_persetujuan_tanpa_catatan_menyimpan_catatan_kosong(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $r = $this->pengajuan($p, $pel);

        $this->setujui($p, $r)->assertSessionHasNoErrors();

        $this->assertSame(PengajuanReschedule::DISETUJUI, $r->fresh()->status);
        $this->assertNull($r->fresh()->catatan_admin);
    }

    public function test_catatan_persetujuan_terlalu_panjang_ditolak_dan_tidak_memproses(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lama = $p->tanggal_acara->toDateString();
        $r = $this->pengajuan($p, $pel);

        $this->setujui($p, $r, ['catatan_admin' => str_repeat('c', 256)])
            ->assertRedirect($this->urlShow($p))
            ->assertSessionHasErrors('catatan_admin');

        $this->assertSame(PengajuanReschedule::MENUNGGU, $r->fresh()->status);
        $this->assertSame($lama, $p->fresh()->tanggal_acara->toDateString());
        $this->assertDatabaseCount('riwayat_reschedule', 0);
    }

    public function test_persetujuan_ditolak_bila_kuota_tanggal_baru_penuh_dan_batasnya_inklusif(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lama = $p->tanggal_acara->toDateString();
        $penuh = $this->hariKe(60);

        $lain = [];
        for ($i = 0; $i < 3; $i++) {
            $lain[] = $this->pesanan(null, ['tanggal_acara' => $penuh]);
        }
        $r = $this->pengajuan($p, $pel, ['tanggal_baru' => $penuh]);

        $this->setujui($p, $r)->assertRedirect($this->urlShow($p))->assertSessionHasErrors('pengajuan');
        $this->assertStringContainsString('sudah penuh', session('errors')->first('pengajuan'));
        // Galat dialihkan ke kunci 'pengajuan': kunci 'tanggal_baru' akan membuka modal Ubah Tanggal yang tidak terkait.
        $this->assertFalse(session('errors')->has('tanggal_baru'));

        $this->assertSame(PengajuanReschedule::MENUNGGU, $r->fresh()->status);
        $this->assertSame($lama, $p->fresh()->tanggal_acara->toDateString());
        $this->assertDatabaseCount('riwayat_reschedule', 0);

        // Satu pesanan di tanggal itu dibatalkan: tersisa 2 pesanan lain + pesanan ini = tepat 3 (batas), masih lolos.
        $lain[0]->update(['status_pemesanan' => 'Dibatalkan']);
        $this->setujui($p, $r)->assertSessionHasNoErrors();

        $this->assertSame(PengajuanReschedule::DISETUJUI, $r->fresh()->status);
        $this->assertSame($penuh, $p->fresh()->tanggal_acara->toDateString());
    }

    public function test_persetujuan_ditolak_bila_pesanan_sudah_selesai_atau_dibatalkan(): void
    {
        $pel = $this->pelanggan();

        foreach (['Selesai' => 'selesai', 'Dibatalkan' => 'dibatalkan'] as $status => $kata) {
            $p = $this->pesanan($pel, ['status_pemesanan' => $status]);
            $lama = $p->tanggal_acara->toDateString();
            $r = $this->pengajuan($p, $pel);

            $this->setujui($p, $r)->assertSessionHasErrors('pengajuan');
            $this->assertStringContainsString($kata, session('errors')->first('pengajuan'));

            $this->assertSame(PengajuanReschedule::MENUNGGU, $r->fresh()->status);
            $this->assertSame($lama, $p->fresh()->tanggal_acara->toDateString());
        }

        $this->assertDatabaseCount('riwayat_reschedule', 0);
    }

    public function test_persetujuan_ditolak_bila_tanggal_baru_sudah_lewat_atau_sama_dengan_tanggal_acara_saat_ini(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lama = $p->tanggal_acara->toDateString();

        // Pengajuan lama yang tanggal barunya kini sudah terlewat.
        $lewat = $this->pengajuan($p, $pel, ['tanggal_baru' => $this->hariKe(-3)]);
        $this->setujui($p, $lewat)->assertSessionHasErrors('pengajuan');
        $this->assertStringContainsString('sudah terlewat', session('errors')->first('pengajuan'));
        $this->assertSame(PengajuanReschedule::MENUNGGU, $lewat->fresh()->status);

        // Tanggal yang diajukan ternyata sama dengan tanggal acara saat ini (mis. admin sudah memindahkannya manual).
        $sama = $this->pengajuan($p, $pel, ['tanggal_baru' => $lama]);
        $this->setujui($p, $sama)->assertSessionHasErrors('pengajuan');
        $this->assertStringContainsString('sudah sama', session('errors')->first('pengajuan'));
        $this->assertSame(PengajuanReschedule::MENUNGGU, $sama->fresh()->status);

        $this->assertSame($lama, $p->fresh()->tanggal_acara->toDateString());
        $this->assertDatabaseCount('riwayat_reschedule', 0);
    }

    public function test_jendela_h_minus_30_tidak_dipaksakan_ke_admin(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        // Diajukan saat masih H-31 lebih, tetapi baru ditinjau ketika hari bergeser: tanggal baru kini 20 hari lagi (di bawah H-30).
        // Sama seperti reschedule manual admin, ini keputusan operasional admin; yang dijaga hanya kuota dan tanggal tidak lampau.
        $baru = $this->hariKe(20);
        $r = $this->pengajuan($p, $pel, ['tanggal_baru' => $baru]);

        $this->setujui($p, $r)->assertSessionHasNoErrors();

        $this->assertSame($baru, $p->fresh()->tanggal_acara->toDateString());
        $this->assertSame(PengajuanReschedule::DISETUJUI, $r->fresh()->status);
    }

    public function test_persetujuan_tidak_menyentuh_pesanan_lain_milik_pelanggan_yang_sama(): void
    {
        $pel = $this->pelanggan();
        $a = $this->pesanan($pel);
        $b = $this->pesanan($pel);
        $tanggalB = $b->tanggal_acara->toDateString();
        $r = $this->pengajuan($a, $pel);

        $this->setujui($a, $r)->assertSessionHasNoErrors();

        $this->assertSame($tanggalB, $b->fresh()->tanggal_acara->toDateString());
        $this->assertSame(0, $b->pengajuanReschedule()->count());
    }

    /* =====================================================================
     *  TOLAK
     * ===================================================================== */

    public function test_admin_menolak_menyimpan_alasan_dan_tanggal_acara_tetap(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lama = $p->tanggal_acara->toDateString();
        $r = $this->pengajuan($p, $pel);

        $this->tolak($p, $r, ['alasan_penolakan' => 'Tanggal tersebut sudah penuh, silakan ajukan tanggal lain.'])
            ->assertRedirect($this->urlShow($p) . '#pengajuan-reschedule')
            ->assertSessionHas('ok')
            ->assertSessionHasNoErrors();

        $r->refresh();
        $this->assertSame(PengajuanReschedule::DITOLAK, $r->status);
        $this->assertSame('Tanggal tersebut sudah penuh, silakan ajukan tanggal lain.', $r->catatan_admin);
        $this->assertSame($this->admin()->id, (int) $r->diproses_oleh);
        $this->assertNotNull($r->diproses_pada);

        // Tanggal acara tetap dan tidak ada perubahan jadwal yang tercatat.
        $this->assertSame($lama, $p->fresh()->tanggal_acara->toDateString());
        $this->assertDatabaseCount('riwayat_reschedule', 0);
    }

    public function test_alasan_penolakan_wajib_dan_dibatasi_panjangnya(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $r = $this->pengajuan($p, $pel);

        $kasus = [
            'tanpa alasan' => [null, 'wajib diisi'],
            'hanya spasi' => ['   ', 'wajib diisi'],
            'terlalu pendek' => ['abc', 'minimal 5 karakter'],
            'terlalu panjang' => [str_repeat('a', 256), 'maksimal 255 karakter'],
        ];

        foreach ($kasus as $nama => [$isi, $pesan]) {
            $this->tolak($p, $r, ['alasan_penolakan' => $isi])
                ->assertRedirect($this->urlShow($p))
                ->assertSessionHasErrors('alasan_penolakan');
            $this->assertStringContainsString($pesan, session('errors')->first('alasan_penolakan'), "Kasus '{$nama}'");
            $this->assertSame(PengajuanReschedule::MENUNGGU, $r->fresh()->status, "Kasus '{$nama}' tidak boleh memproses pengajuan.");
        }

        // Galat tidak menyentuh kunci milik kartu Konfirmasi Pembayaran.
        $this->assertFalse(session('errors')->has('alasan_tolak'));
    }

    public function test_pengajuan_pesanan_yang_sudah_selesai_atau_dibatalkan_tetap_bisa_ditolak(): void
    {
        $pel = $this->pelanggan();

        foreach (['Selesai', 'Dibatalkan'] as $status) {
            $p = $this->pesanan($pel, ['status_pemesanan' => $status]);
            $r = $this->pengajuan($p, $pel);

            $this->tolak($p, $r, ['alasan_penolakan' => 'Pesanan sudah tidak aktif.'])->assertSessionHasNoErrors();

            $this->assertSame(PengajuanReschedule::DITOLAK, $r->fresh()->status);
        }
    }

    /* =====================================================================
     *  AKSI GANDA
     * ===================================================================== */

    public function test_pengajuan_yang_sudah_disetujui_tidak_bisa_diproses_ulang(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $baru = $this->hariKe(60);
        $r = $this->pengajuan($p, $pel, ['tanggal_baru' => $baru]);

        $this->setujui($p, $r, ['catatan_admin' => 'Disetujui pertama.'])->assertSessionHasNoErrors();

        // Setujui lagi (klik ganda / admin lain): ditolak, tidak ada riwayat ganda.
        $this->setujui($p, $r)->assertSessionHasErrors('pengajuan');
        $this->assertStringContainsString('sudah diproses (Disetujui)', session('errors')->first('pengajuan'));

        // Tolak sesudah disetujui: ditolak juga, dan catatan persetujuan tidak tertimpa.
        $this->tolak($p, $r, ['alasan_penolakan' => 'Mencoba menolak setelah disetujui.'])->assertSessionHasErrors('pengajuan');

        $r->refresh();
        $this->assertSame(PengajuanReschedule::DISETUJUI, $r->status);
        $this->assertSame('Disetujui pertama.', $r->catatan_admin);
        $this->assertSame($baru, $p->fresh()->tanggal_acara->toDateString());
        $this->assertSame(1, RiwayatReschedule::count());
    }

    public function test_pengajuan_yang_sudah_ditolak_tidak_bisa_diproses_ulang(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lama = $p->tanggal_acara->toDateString();
        $r = $this->pengajuan($p, $pel);

        $this->tolak($p, $r, ['alasan_penolakan' => 'Alasan penolakan pertama.'])->assertSessionHasNoErrors();

        // Tolak lagi: ditolak, alasan pertama tidak tertimpa.
        $this->tolak($p, $r, ['alasan_penolakan' => 'Alasan penolakan kedua.'])->assertSessionHasErrors('pengajuan');
        $this->assertStringContainsString('sudah diproses (Ditolak)', session('errors')->first('pengajuan'));

        // Setujui sesudah ditolak: ditolak, tanggal acara tetap.
        $this->setujui($p, $r)->assertSessionHasErrors('pengajuan');

        $r->refresh();
        $this->assertSame(PengajuanReschedule::DITOLAK, $r->status);
        $this->assertSame('Alasan penolakan pertama.', $r->catatan_admin);
        $this->assertSame($lama, $p->fresh()->tanggal_acara->toDateString());
        $this->assertDatabaseCount('riwayat_reschedule', 0);
    }

    public function test_service_membaca_ulang_status_setelah_terkunci_sehingga_salinan_basi_tidak_lolos(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $r = $this->pengajuan($p, $pel);
        $basi = PengajuanReschedule::findOrFail($r->id);   // salinan di memori yang akan menjadi usang
        $layanan = app(PengajuanRescheduleService::class);

        $layanan->setujui($r, $this->admin());

        $this->assertSame(PengajuanReschedule::MENUNGGU, $basi->status, 'Salinan memori masih menyangka Menunggu.');

        foreach ([
            'setujui' => fn () => $layanan->setujui($basi, $this->admin()),
            'tolak' => fn () => $layanan->tolak($basi, $this->admin(), 'Mencoba lagi dengan model basi.'),
        ] as $aksi => $panggil) {
            try {
                $panggil();
                $this->fail("{$aksi} dengan salinan basi seharusnya ditolak.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('pengajuan', $e->errors());
            }
        }

        $this->assertSame(PengajuanReschedule::DISETUJUI, $r->fresh()->status);
        $this->assertSame(1, RiwayatReschedule::count());
    }

    /* =====================================================================
     *  AKSES
     * ===================================================================== */

    public function test_tamu_ditolak_di_rute_admin_pengajuan_reschedule(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lama = $p->tanggal_acara->toDateString();
        $r = $this->pengajuan($p, $pel);

        $this->post($this->urlSetujui($p, $r))->assertRedirect(route('admin.login'));
        $this->post($this->urlTolak($p, $r), ['alasan_penolakan' => 'Alasan yang jelas.'])->assertRedirect(route('admin.login'));
        $this->get($this->urlShow($p))->assertRedirect(route('admin.login'));
        $this->get(route('admin.pemesanan.index', ['reschedule' => 'menunggu']))->assertRedirect(route('admin.login'));

        $this->assertSame(PengajuanReschedule::MENUNGGU, $r->fresh()->status);
        $this->assertSame($lama, $p->fresh()->tanggal_acara->toDateString());
        $this->assertDatabaseCount('riwayat_reschedule', 0);
    }

    public function test_pelanggan_biasa_ditolak_di_rute_admin_pengajuan_reschedule(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lama = $p->tanggal_acara->toDateString();
        $r = $this->pengajuan($p, $pel);

        // actingAs(..., 'pelanggan') ikut menjadikan 'pelanggan' guard bawaan selama test; kembalikan ke 'web' (guard admin)
        // seperti di aplikasi sungguhan, tempat akun pelanggan tidak pernah dikenali oleh middleware 'auth' admin.
        $this->actingAs($pel, 'pelanggan');
        $this->app['auth']->shouldUse('web');

        $this->post($this->urlSetujui($p, $r))->assertRedirect(route('admin.login'));
        $this->post($this->urlTolak($p, $r), ['alasan_penolakan' => 'Alasan yang jelas.'])->assertRedirect(route('admin.login'));
        $this->get($this->urlShow($p))->assertRedirect(route('admin.login'));
        $this->get(route('admin.pemesanan.index'))->assertRedirect(route('admin.login'));

        $this->assertSame(PengajuanReschedule::MENUNGGU, $r->fresh()->status);
        $this->assertSame($lama, $p->fresh()->tanggal_acara->toDateString());
        $this->assertDatabaseCount('riwayat_reschedule', 0);
    }

    public function test_pengajuan_harus_milik_pesanan_di_url(): void
    {
        $pel = $this->pelanggan();
        $a = $this->pesanan($pel);
        $b = $this->pesanan($pel);
        $tanggalB = $b->tanggal_acara->toDateString();
        $r = $this->pengajuan($b, $pel);

        // Pengajuan milik pesanan B dikirim lewat URL pesanan A: ditolak 404, tidak ada yang berubah.
        $this->setujui($a, $r)->assertNotFound();
        $this->tolak($a, $r, ['alasan_penolakan' => 'Alasan yang jelas.'])->assertNotFound();

        $this->assertSame(PengajuanReschedule::MENUNGGU, $r->fresh()->status);
        $this->assertSame($tanggalB, $b->fresh()->tanggal_acara->toDateString());
        $this->assertDatabaseCount('riwayat_reschedule', 0);
    }

    /* =====================================================================
     *  TAMPILAN ADMIN: detail pesanan
     * ===================================================================== */

    public function test_detail_pesanan_tanpa_pengajuan_tidak_menampilkan_kartu_pengajuan(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $this->actingAs($this->admin())->get($this->urlShow($p))->assertOk()
            ->assertDontSee('Pengajuan Reschedule Pelanggan')
            ->assertDontSee('id="pengajuan-reschedule"', false);
    }

    public function test_detail_pesanan_menampilkan_pengajuan_menunggu_dengan_aksi_dan_escape(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $alasan = '<script>alert("x")</script> Keluarga besar baru bisa hadir';
        $r = $this->pengajuan($p, $pel, ['alasan' => $alasan]);

        $this->actingAs($this->admin())->get($this->urlShow($p))->assertOk()
            ->assertSee('Pengajuan Reschedule Pelanggan')
            ->assertSee('id="pengajuan-reschedule"', false)
            ->assertSee('1 menunggu tanggapan')
            // Tanggal lama vs tanggal baru yang diajukan, dan pemohonnya.
            ->assertSee(tgl_long($p->tanggal_acara))
            ->assertSee(tgl_long($r->tanggal_baru))
            ->assertSee($pel->nama)
            ->assertSee('Kuota tanggal yang diminta')
            ->assertSee('3 dari 3 slot tersisa')
            // Alasan pelanggan selalu ter-escape.
            ->assertSee(e($alasan), false)
            ->assertDontSee('<script>alert("x")</script>', false)
            // Aksi Setujui dan form Tolak dengan input alasan.
            ->assertSee('action="' . $this->urlSetujui($p, $r) . '"', false)
            ->assertSee('action="' . $this->urlTolak($p, $r) . '"', false)
            ->assertSee('name="catatan_admin"', false)
            ->assertSee('name="alasan_penolakan"', false)
            ->assertSee('name="_token"', false);
    }

    public function test_detail_pesanan_menampilkan_kuota_penuh_dan_peringatan_tanggal_berubah(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $penuh = $this->hariKe(60);
        for ($i = 0; $i < 3; $i++) {
            $this->pesanan(null, ['tanggal_acara' => $penuh]);
        }
        $this->pengajuan($p, $pel, ['tanggal_baru' => $penuh]);
        // Tanggal acara berubah (mis. reschedule manual) setelah pengajuan dibuat.
        $p->update(['tanggal_acara' => $this->hariKe(50)]);

        $this->actingAs($this->admin())->get($this->urlShow($p))->assertOk()
            ->assertSee('Penuh (3 dari 3 terpakai)')
            ->assertSee('Tanggal acara sudah berubah sejak pengajuan dibuat');
    }

    public function test_detail_pesanan_dibatalkan_hanya_menawarkan_tolak_bukan_setujui(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['status_pemesanan' => 'Dibatalkan']);
        $r = $this->pengajuan($p, $pel);

        $this->actingAs($this->admin())->get($this->urlShow($p))->assertOk()
            ->assertSee('pengajuan tidak dapat disetujui')
            ->assertDontSee('action="' . $this->urlSetujui($p, $r) . '"', false)
            ->assertSee('action="' . $this->urlTolak($p, $r) . '"', false);
    }

    public function test_detail_pesanan_menampilkan_pengajuan_yang_sudah_diproses_tanpa_aksi_dan_dengan_escape(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $ditolak = $this->pengajuan($p, $pel, [
            'status' => PengajuanReschedule::DITOLAK, 'catatan_admin' => '<b>Penuh</b> di tanggal itu',
            'diproses_oleh' => $this->admin()->id, 'diproses_pada' => now(),
        ]);
        $disetujui = $this->pengajuan($p, $pel, [
            'status' => PengajuanReschedule::DISETUJUI, 'catatan_admin' => '<i>Siap</i> kami atur',
            'diproses_oleh' => $this->admin()->id, 'diproses_pada' => now(),
        ]);

        $this->actingAs($this->admin())->get($this->urlShow($p))->assertOk()
            ->assertSee('Ditolak oleh Ike')
            ->assertSee('Disetujui oleh Ike')
            ->assertSee(e('<b>Penuh</b> di tanggal itu'), false)->assertDontSee('<b>Penuh</b>', false)
            ->assertSee(e('<i>Siap</i> kami atur'), false)->assertDontSee('<i>Siap</i>', false)
            ->assertDontSee('menunggu tanggapan')
            ->assertDontSee('action="' . $this->urlSetujui($p, $ditolak) . '"', false)
            ->assertDontSee('action="' . $this->urlTolak($p, $ditolak) . '"', false)
            ->assertDontSee('action="' . $this->urlSetujui($p, $disetujui) . '"', false);
    }

    public function test_galat_aturan_tampil_di_kartu_pengajuan_tanpa_membuka_modal_atau_kartu_lain(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $penuh = $this->hariKe(60);
        for ($i = 0; $i < 3; $i++) {
            $this->pesanan(null, ['tanggal_acara' => $penuh]);
        }
        $r = $this->pengajuan($p, $pel, ['tanggal_baru' => $penuh]);

        $this->sebagaiAdmin($p)->followingRedirects()->post($this->urlSetujui($p, $r))
            ->assertOk()
            ->assertSee('Pengajuan tidak dapat diproses')
            ->assertSee('sudah penuh')
            // Modal "Ubah Tanggal" dan kartu "Konfirmasi Pembayaran" tidak ikut terpengaruh.
            ->assertDontSee('id="mRes" class="modal open"', false)
            ->assertDontSee('Konfirmasi tidak dapat diproses');
    }

    public function test_galat_alasan_penolakan_tampil_di_form_tolak_dengan_isian_dipertahankan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $r = $this->pengajuan($p, $pel);

        $this->sebagaiAdmin($p)->followingRedirects()
            ->post($this->urlTolak($p, $r), ['_pengajuan' => $r->id, 'alasan_penolakan' => 'abc'])
            ->assertOk()
            ->assertSee('Alasan penolakan minimal 5 karakter')
            ->assertSee('!border-red-400', false)
            ->assertSee('>abc</textarea>', false)
            ->assertDontSee('Konfirmasi tidak dapat diproses');

        $this->assertSame(PengajuanReschedule::MENUNGGU, $r->fresh()->status);
    }

    /* =====================================================================
     *  TAMPILAN ADMIN: daftar pemesanan (antrean)
     * ===================================================================== */

    public function test_daftar_pemesanan_menandai_dan_menyaring_pesanan_dengan_pengajuan_menunggu(): void
    {
        $pel = $this->pelanggan();
        $a = $this->pesanan($pel);   // punya pengajuan menunggu
        $b = $this->pesanan($pel);   // tanpa pengajuan
        $c = $this->pesanan($pel);   // pengajuan sudah ditolak
        $this->pengajuan($a, $pel);
        $this->pengajuan($c, $pel, ['status' => PengajuanReschedule::DITOLAK, 'catatan_admin' => 'Penuh.']);
        $admin = $this->admin();

        // Tanpa filter: semua tampil, hanya pesanan A yang diberi penanda, dan ada banner serta opsi filter berisi jumlahnya.
        $res = $this->actingAs($admin)->get(route('admin.pemesanan.index'))->assertOk()
            ->assertSee($a->kode)->assertSee($b->kode)->assertSee($c->kode)
            ->assertSee('1 pesanan')
            ->assertSee('punya pengajuan reschedule yang menunggu tanggapan')
            ->assertSee('Pengajuan Reschedule Menunggu (1)');
        $this->assertSame(1, substr_count($res->getContent(), '>Reschedule menunggu</a>'));
        $res->assertSee($this->urlShow($a) . '#pengajuan-reschedule', false);

        // Filter antrean: hanya pesanan dengan pengajuan Menunggu; banner disembunyikan karena sudah di antrean.
        $this->actingAs($admin)->get(route('admin.pemesanan.index', ['reschedule' => 'menunggu']))->assertOk()
            ->assertSee($a->kode)->assertDontSee($b->kode)->assertDontSee($c->kode)
            ->assertDontSee('punya pengajuan reschedule yang menunggu tanggapan');
    }

    public function test_antrean_kosong_setelah_pengajuan_diproses_dan_banner_hilang(): void
    {
        $pel = $this->pelanggan();
        $a = $this->pesanan($pel);
        $r = $this->pengajuan($a, $pel);

        $this->tolak($a, $r, ['alasan_penolakan' => 'Tanggal tidak tersedia.'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin())->get(route('admin.pemesanan.index'))->assertOk()
            ->assertSee($a->kode)
            ->assertDontSee('punya pengajuan reschedule yang menunggu tanggapan')
            ->assertDontSee('>Reschedule menunggu</a>', false);
        $this->actingAs($this->admin())->get(route('admin.pemesanan.index', ['reschedule' => 'menunggu']))->assertOk()
            ->assertDontSee($a->kode);
    }

    /* =====================================================================
     *  TAMPILAN PELANGGAN: client/status.blade.php
     * ===================================================================== */

    public function test_pelanggan_melihat_hasil_persetujuan_di_halaman_status(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $baru = $this->hariKe(60);
        $tglBaru = tgl_long(Carbon::parse($baru));
        $r = $this->pengajuan($p, $pel, ['tanggal_baru' => $baru, 'alasan' => 'Keluarga besar baru dapat hadir pada tanggal tersebut.']);

        $this->setujui($p, $r, ['catatan_admin' => 'Tanggal baru sudah kami amankan.'])->assertSessionHasNoErrors();

        $this->actingAs($pel, 'pelanggan')->get($this->urlStatus($p))->assertOk()
            // Tanggal acara di pesanan sudah yang baru.
            ->assertSee($tglBaru)
            ->assertSee('Pengajuan terakhir Anda disetujui')
            ->assertSee('Tanggal acara Anda saat ini: ' . $tglBaru)
            // Riwayat pengajuan: status, tanggal baru, dan catatan admin.
            ->assertSee('Riwayat Pengajuan')
            ->assertSee('Disetujui')
            ->assertSee('Pengajuan disetujui')
            ->assertSee('Tanggal acara dipindahkan ke ' . $tglBaru)
            ->assertSee('Tanggal baru sudah kami amankan.')
            // Perubahan yang sudah diterapkan juga tampil di tabel Perubahan Tanggal Acara.
            ->assertSee('Perubahan Tanggal Acara')
            ->assertSee('Pengajuan pelanggan: Keluarga besar baru dapat hadir pada tanggal tersebut.')
            // Tidak ada yang menunggu, jadi pelanggan boleh mengajukan lagi.
            ->assertSee('id="formReschedule"', false)
            ->assertDontSee('Menunggu tanggapan tim kami');
    }

    public function test_pelanggan_melihat_status_ditolak_beserta_alasan_dan_tanggal_acara_tetap(): void
    {
        $pel = $this->pelanggan();
        $lain = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lama = tgl_long($p->tanggal_acara);
        $r = $this->pengajuan($p, $pel);
        $alasan = 'Tanggal <b>tersebut</b> sudah penuh & tidak tersedia.';

        $this->tolak($p, $r, ['alasan_penolakan' => $alasan])->assertSessionHasNoErrors();

        $this->actingAs($pel, 'pelanggan')->get($this->urlStatus($p))->assertOk()
            ->assertSee('Pengajuan terakhir Anda ditolak')
            ->assertSee('Tanggal acara Anda saat ini: ' . $lama)
            ->assertSee('Riwayat Pengajuan')
            ->assertSee('Ditolak')
            ->assertSee('Alasan penolakan')
            // Alasan dari admin ter-escape.
            ->assertSee(e($alasan), false)
            ->assertDontSee('<b>tersebut</b>', false)
            // Tidak ada perubahan jadwal yang diterapkan, dan pelanggan boleh mengajukan lagi.
            ->assertDontSee('Perubahan Tanggal Acara')
            ->assertSee('id="formReschedule"', false);

        // Hanya pemilik pesanan yang melihatnya.
        $this->actingAs($lain, 'pelanggan')->get($this->urlStatus($p))->assertForbidden();
    }

    public function test_pelanggan_melihat_pengajuan_yang_masih_menunggu_tanpa_keputusan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->pengajuan($p, $pel);

        $this->actingAs($pel, 'pelanggan')->get($this->urlStatus($p))->assertOk()
            ->assertSee('Menunggu tanggapan tim kami')
            ->assertSee('Menunggu')
            ->assertDontSee('Pengajuan terakhir Anda ditolak')
            ->assertDontSee('Pengajuan terakhir Anda disetujui')
            ->assertDontSee('id="formReschedule"', false);
    }
}
