<?php

namespace Tests\Feature;

use App\Models\{Klien, Pelanggan, PengajuanReschedule, Pemesanan};
use App\Services\PengajuanRescheduleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Tahap 5C: pengajuan reschedule mandiri oleh pelanggan di halaman status pesanan (client/status.blade.php).
 *
 * Yang diuji: akses tamu dan lintas akun ditolak, syarat kelayakan pesanan (status, batas H-30, satu pengajuan menunggu),
 * validasi tanggal baru (format, beda dari tanggal saat ini, jendela H-30..H-90, kuota) dan alasan, penyimpanan pengajuan
 * (tanpa mengubah tanggal acara), serta rendering form dan riwayat (ter-escape, old(), pesan galat).
 *
 * Pesanan uji berlangsung 45 hari lagi (WIB); tanggal baru bawaan 60 hari lagi. Jendela tanggal: H-30..H-90, kuota 3 per tanggal.
 */
class PengajuanRescheduleTest extends TestCase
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
            'ikes.pemesanan.reschedule_h_min' => 30, 'ikes.pemesanan.maks_per_tanggal' => 3,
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

    /** Tanggal 'Y-m-d' N hari dari hari ini menurut WIB. */
    private function hariKe(int $n): string
    {
        return now('Asia/Jakarta')->addDays($n)->toDateString();
    }

    /** $pel null = pesanan lama tanpa akun. */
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

    /** Pengajuan yang sudah ada langsung lewat model (untuk menguji tampilan dan aturan satu pengajuan menunggu). */
    private function pengajuan(Pemesanan $p, ?Pelanggan $pel, array $o = []): PengajuanReschedule
    {
        return PengajuanReschedule::create(array_merge([
            'pemesanan_id' => $p->id, 'pelanggan_id' => $pel?->id,
            'tanggal_lama' => $p->tanggal_acara->toDateString(), 'tanggal_baru' => $this->hariKe(60),
            'alasan' => 'Keluarga besar baru dapat hadir pada tanggal tersebut.', 'status' => PengajuanReschedule::MENUNGGU,
        ], $o));
    }

    private function payload(array $o = []): array
    {
        return array_merge([
            'tanggal_baru' => $this->hariKe(60),
            'alasan' => 'Keluarga besar baru dapat hadir pada tanggal tersebut.',
        ], $o);
    }

    private function urlKirim(Pemesanan $p): string
    {
        return route('pemesanan.reschedule.store', $p);
    }

    private function urlStatus(Pemesanan $p): string
    {
        return route('pemesanan.status', $p);
    }

    /** Kirim pengajuan sebagai pelanggan, dari halaman status (agar redirect galat kembali ke sana). */
    private function kirim(Pelanggan $pel, Pemesanan $p, array $o = [], bool $ikuti = false)
    {
        $c = $this->actingAs($pel, 'pelanggan')->from($this->urlStatus($p));
        if ($ikuti) {
            $c = $c->followingRedirects();
        }

        return $c->post($this->urlKirim($p), $this->payload($o));
    }

    private function halamanStatus(Pelanggan $pel, Pemesanan $p)
    {
        return $this->actingAs($pel, 'pelanggan')->get($this->urlStatus($p));
    }

    /* =====================================================================
     *  AKSES: tamu dan lintas akun
     * ===================================================================== */

    public function test_tamu_diarahkan_ke_login_dengan_tujuan_kembali_dan_tidak_menyimpan(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $this->post($this->urlKirim($p), $this->payload())
            ->assertRedirect(route('pelanggan.login'))
            ->assertSessionHas('pelanggan.intended', $this->urlStatus($p))
            ->assertSessionHas('info', 'Silakan login untuk mengajukan reschedule.');

        // Kode yang tidak ada diperlakukan sama: tamu tidak bisa membedakan kode yang ada dan tidak ada.
        $this->post(route('pemesanan.reschedule.store', 'IKG-2000-999'), $this->payload())->assertRedirect(route('pelanggan.login'));
        // Halaman status (tempat form berada) juga tertutup bagi tamu.
        $this->get($this->urlStatus($p))->assertRedirect(route('pelanggan.login'));

        $this->assertDatabaseCount('pengajuan_reschedule', 0);
    }

    public function test_pelanggan_lain_ditolak_403_dan_tidak_ada_yang_tersimpan(): void
    {
        $pemilik = $this->pelanggan();
        $penyusup = $this->pelanggan();
        $p = $this->pesanan($pemilik);

        $this->kirim($penyusup, $p)->assertForbidden();
        // 403 datang SEBELUM validasi: isian kosong pun tidak membocorkan apa-apa tentang pesanan orang lain.
        $this->kirim($penyusup, $p, ['tanggal_baru' => null, 'alasan' => null])->assertForbidden();
        // Halaman status pesanan orang lain juga 403, jadi form dan riwayatnya tidak terlihat.
        $this->halamanStatus($penyusup, $p)->assertForbidden();

        $this->assertDatabaseCount('pengajuan_reschedule', 0);
    }

    public function test_pesanan_tanpa_akun_dan_kode_tidak_ada_mendapat_403_yang_sama(): void
    {
        $pel = $this->pelanggan();
        $lama = $this->pesanan(null);   // pesanan lama tanpa akun: tidak dimiliki siapa pun

        $this->kirim($pel, $lama)->assertForbidden();
        $this->actingAs($pel, 'pelanggan')->post(route('pemesanan.reschedule.store', 'IKG-2000-999'), $this->payload())->assertForbidden();

        $this->assertDatabaseCount('pengajuan_reschedule', 0);
    }

    public function test_service_menolak_pelanggan_yang_bukan_pemilik_walau_dipanggil_langsung(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $asing = $this->pelanggan();

        try {
            app(PengajuanRescheduleService::class)->ajukan($p, $asing, $this->payload());
            $this->fail('Pelanggan yang bukan pemilik seharusnya ditolak.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertDatabaseCount('pengajuan_reschedule', 0);
    }

    /* =====================================================================
     *  KELAYAKAN PESANAN
     * ===================================================================== */

    public function test_pesanan_selesai_atau_dibatalkan_tidak_bisa_diajukan(): void
    {
        $pel = $this->pelanggan();

        foreach (['Selesai' => 'sudah selesai', 'Dibatalkan' => 'sudah dibatalkan'] as $status => $kata) {
            $p = $this->pesanan($pel, ['status_pemesanan' => $status]);

            $this->kirim($pel, $p)
                ->assertRedirect($this->urlStatus($p))
                ->assertSessionHasErrors('reschedule');
            $this->assertStringContainsString($kata, session('errors')->first('reschedule'));
        }

        $this->assertDatabaseCount('pengajuan_reschedule', 0);
    }

    public function test_pesanan_dikonfirmasi_masih_bisa_diajukan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['status_pemesanan' => 'Dikonfirmasi']);

        $this->kirim($pel, $p)->assertSessionHasNoErrors();

        $this->assertDatabaseCount('pengajuan_reschedule', 1);
    }

    public function test_batas_h_minus_30_sebelum_acara_inklusif(): void
    {
        $pel = $this->pelanggan();

        // Acara 29 hari lagi: sudah lewat batas H-30, jadwal terkunci.
        $dekat = $this->pesanan($pel, ['tanggal_acara' => $this->hariKe(29)]);
        $this->kirim($pel, $dekat)->assertSessionHasErrors('reschedule');
        $this->assertStringContainsString('H-30', session('errors')->first('reschedule'));
        $this->assertDatabaseCount('pengajuan_reschedule', 0);

        // Acara tepat 30 hari lagi: masih boleh.
        $pas = $this->pesanan($pel, ['tanggal_acara' => $this->hariKe(30)]);
        $this->kirim($pel, $pas)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('pengajuan_reschedule', 1);
    }

    public function test_hanya_satu_pengajuan_menunggu_per_pesanan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p)->assertSessionHasNoErrors();
        $this->kirim($pel, $p, ['tanggal_baru' => $this->hariKe(61)])->assertSessionHasErrors('reschedule');
        $this->assertStringContainsString('menunggu tanggapan', session('errors')->first('reschedule'));
        $this->assertDatabaseCount('pengajuan_reschedule', 1);

        // Setelah diproses (mis. ditolak), pelanggan boleh mengajukan lagi.
        PengajuanReschedule::query()->update(['status' => PengajuanReschedule::DITOLAK]);
        $this->kirim($pel, $p, ['tanggal_baru' => $this->hariKe(61)])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('pengajuan_reschedule', 2);
    }

    /* =====================================================================
     *  VALIDASI: isian, tanggal baru, kuota
     * ===================================================================== */

    public function test_validasi_isian_tanggal_dan_alasan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $kasus = [
            'kosong' => [['tanggal_baru' => null, 'alasan' => null], ['tanggal_baru', 'alasan']],
            'format tanggal salah' => [['tanggal_baru' => '30-12-2026'], ['tanggal_baru']],
            'tanggal tidak ada di kalender' => [['tanggal_baru' => '2026-02-31'], ['tanggal_baru']],
            'alasan terlalu pendek' => [['alasan' => 'pendek'], ['alasan']],
            'alasan terlalu panjang' => [['alasan' => str_repeat('a', 501)], ['alasan']],
        ];

        foreach ($kasus as $nama => [$isian, $kunci]) {
            $this->kirim($pel, $p, $isian)
                ->assertRedirect($this->urlStatus($p))
                ->assertSessionHasErrors($kunci);
            $this->assertSame(0, PengajuanReschedule::count(), "Kasus '{$nama}' tidak boleh menyimpan apa pun.");
        }
    }

    public function test_tanggal_baru_harus_berbeda_dari_tanggal_acara_saat_ini(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['tanggal_baru' => $this->hariKe(45)])->assertSessionHasErrors('tanggal_baru');
        $this->assertStringContainsString('berbeda', session('errors')->first('tanggal_baru'));
        $this->assertDatabaseCount('pengajuan_reschedule', 0);
    }

    public function test_tanggal_baru_di_luar_jendela_ditolak_dan_batasnya_inklusif(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        // Kemarin, H-29 (terlalu dekat), dan H-91 (terlalu jauh) ditolak dengan pesan jendela.
        foreach ([-1, 29, 91] as $hari) {
            $this->kirim($pel, $p, ['tanggal_baru' => $this->hariKe($hari)])->assertSessionHasErrors('tanggal_baru');
            $this->assertStringContainsString('Tanggal baru harus berada antara', session('errors')->first('tanggal_baru'));
        }
        $this->assertDatabaseCount('pengajuan_reschedule', 0);

        // Batas H-30 dan H-90 sama-sama boleh dipilih.
        $this->kirim($pel, $p, ['tanggal_baru' => $this->hariKe(30)])->assertSessionHasNoErrors();
        PengajuanReschedule::query()->update(['status' => PengajuanReschedule::DITOLAK]);
        $this->kirim($pel, $p, ['tanggal_baru' => $this->hariKe(90)])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('pengajuan_reschedule', 2);
    }

    public function test_tanggal_baru_yang_kuotanya_penuh_ditolak_dan_pesanan_batal_tidak_dihitung(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $penuh = $this->hariKe(60);

        $lain = [];
        for ($i = 0; $i < 3; $i++) {
            $lain[] = $this->pesanan(null, ['tanggal_acara' => $penuh]);
        }

        $this->kirim($pel, $p, ['tanggal_baru' => $penuh])->assertSessionHasErrors('tanggal_baru');
        $this->assertStringContainsString('sudah penuh', session('errors')->first('tanggal_baru'));
        $this->assertDatabaseCount('pengajuan_reschedule', 0);

        // Satu pesanan di tanggal itu dibatalkan: slot terbebas, pengajuan lolos.
        $lain[0]->update(['status_pemesanan' => 'Dibatalkan']);
        $this->kirim($pel, $p, ['tanggal_baru' => $penuh])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('pengajuan_reschedule', 1);
    }

    /* =====================================================================
     *  PENYIMPANAN
     * ===================================================================== */

    public function test_pengajuan_tersimpan_tanpa_mengubah_tanggal_acara(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lama = $p->tanggal_acara->toDateString();
        $baru = $this->hariKe(60);

        $this->kirim($pel, $p, ['tanggal_baru' => $baru, 'alasan' => 'Gedung yang kami pilih baru kosong di tanggal ini.'])
            ->assertRedirect($this->urlStatus($p) . '#ajukan-reschedule')
            ->assertSessionHas('ok')
            ->assertSessionHasNoErrors();

        $r = PengajuanReschedule::sole();
        $this->assertSame($p->id, (int) $r->pemesanan_id);
        $this->assertSame($pel->id, (int) $r->pelanggan_id);
        $this->assertSame($lama, $r->tanggal_lama->toDateString());
        $this->assertSame($baru, $r->tanggal_baru->toDateString());
        $this->assertSame('Gedung yang kami pilih baru kosong di tanggal ini.', $r->alasan);
        $this->assertSame(PengajuanReschedule::MENUNGGU, $r->status);
        $this->assertNull($r->diproses_pada);

        // Hanya permintaan: tanggal acara tetap, dan tidak ada catatan perubahan admin.
        $this->assertSame($lama, $p->fresh()->tanggal_acara->toDateString());
        $this->assertDatabaseCount('riwayat_reschedule', 0);
    }

    public function test_pengajuan_satu_pesanan_tidak_memengaruhi_pesanan_lain(): void
    {
        $pel = $this->pelanggan();
        $a = $this->pesanan($pel);
        $b = $this->pesanan($pel);

        $this->kirim($pel, $a)->assertSessionHasNoErrors();

        $this->assertSame(0, $b->pengajuanReschedule()->count());
        $this->assertSame(1, $a->pengajuanReschedule()->count());
    }

    /* =====================================================================
     *  TAMPILAN: client/status.blade.php
     * ===================================================================== */

    public function test_status_menampilkan_form_untuk_pesanan_layak(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Ajukan Reschedule')
            ->assertSee('id="formReschedule"', false)
            ->assertSee('action="' . $this->urlKirim($p) . '"', false)
            ->assertSee('name="_token"', false)
            ->assertSee('name="tanggal_baru"', false)
            ->assertSee('name="alasan"', false)
            ->assertSee('min="' . $this->hariKe(30) . '"', false)
            ->assertSee('max="' . $this->hariKe(90) . '"', false)
            ->assertSee('Kirim Pengajuan Reschedule')
            ->assertDontSee('Riwayat Pengajuan')
            ->assertDontSee('Menunggu tanggapan tim kami');
    }

    public function test_pesanan_selesai_atau_dibatalkan_tanpa_riwayat_menyembunyikan_bagian_reschedule(): void
    {
        $pel = $this->pelanggan();

        foreach (['Selesai', 'Dibatalkan'] as $status) {
            $p = $this->pesanan($pel, ['status_pemesanan' => $status]);

            $this->halamanStatus($pel, $p)->assertOk()
                ->assertDontSee('Ajukan Reschedule')
                ->assertDontSee('id="formReschedule"', false);
        }
    }

    public function test_pesanan_selesai_dengan_riwayat_menampilkan_riwayat_tanpa_form(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['status_pemesanan' => 'Selesai']);
        $this->pengajuan($p, $pel, ['status' => PengajuanReschedule::DISETUJUI, 'diproses_pada' => now()]);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Riwayat Pengajuan')
            ->assertSee('Disetujui')
            ->assertDontSee('id="formReschedule"', false)
            ->assertDontSee('Kirim Pengajuan Reschedule');
    }

    public function test_acara_terlalu_dekat_menampilkan_penjelasan_tanpa_form(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['tanggal_acara' => $this->hariKe(10)]);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Ajukan Reschedule')
            ->assertSee('paling lambat H-30 sebelum acara')
            ->assertSee('Jadwal Anda sudah terlalu dekat')
            ->assertDontSee('id="formReschedule"', false);
    }

    public function test_pengajuan_menunggu_menampilkan_pemberitahuan_dan_menyembunyikan_form(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->pengajuan($p, $pel, ['alasan' => 'Menyesuaikan jadwal keluarga.']);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Menunggu tanggapan tim kami')
            ->assertSee('Riwayat Pengajuan')
            ->assertSee('Menunggu')                       // badge status
            ->assertSee('Menyesuaikan jadwal keluarga.')
            ->assertDontSee('id="formReschedule"', false)
            ->assertDontSee('Kirim Pengajuan Reschedule');
    }

    public function test_riwayat_menampilkan_status_dan_catatan_admin_dengan_escape(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $alasan = '<script>alert("x")</script> Ada acara keluarga';
        $catatan = '<b>Tanggal</b> sudah dipakai';
        $this->pengajuan($p, $pel, ['status' => PengajuanReschedule::DITOLAK, 'alasan' => $alasan, 'catatan_admin' => $catatan, 'diproses_pada' => now()]);
        $this->pengajuan($p, $pel, ['status' => PengajuanReschedule::DISETUJUI, 'alasan' => 'Revisi', 'catatan_admin' => '<i>Silakan siapkan</i>', 'diproses_pada' => now()]);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Riwayat Pengajuan')
            ->assertSee('Ditolak')
            ->assertSee('Alasan penolakan')
            ->assertSee('Pengajuan disetujui')
            // Isi dari pelanggan dan admin selalu ter-escape.
            ->assertSee(e($alasan), false)->assertDontSee('<script>alert("x")</script>', false)
            ->assertSee(e($catatan), false)->assertDontSee('<b>Tanggal</b>', false)
            ->assertSee(e('<i>Silakan siapkan</i>'), false)->assertDontSee('<i>Silakan siapkan</i>', false)
            // Tidak ada yang menunggu, jadi pelanggan boleh mengajukan lagi.
            ->assertSee('id="formReschedule"', false);
    }

    public function test_riwayat_hanya_milik_pesanan_yang_dibuka(): void
    {
        $pel = $this->pelanggan();
        $a = $this->pesanan($pel);
        $b = $this->pesanan($pel);
        $this->pengajuan($b, $pel, ['alasan' => 'ALASAN-KHUSUS-PESANAN-B']);

        $this->halamanStatus($pel, $a)->assertOk()
            ->assertDontSee('ALASAN-KHUSUS-PESANAN-B')
            ->assertDontSee('Riwayat Pengajuan');
        $this->halamanStatus($pel, $b)->assertOk()->assertSee('ALASAN-KHUSUS-PESANAN-B');
    }

    public function test_pengiriman_berhasil_menampilkan_pesan_dan_riwayat(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['alasan' => 'Gedung baru tersedia pada tanggal ini.'], ikuti: true)
            ->assertOk()
            ->assertSee('Pengajuan reschedule terkirim dan menunggu tanggapan tim kami')
            ->assertSee('Menunggu tanggapan tim kami')
            ->assertSee('Riwayat Pengajuan')
            ->assertSee('Gedung baru tersedia pada tanggal ini.')
            ->assertDontSee('id="formReschedule"', false);
    }

    public function test_galat_validasi_menampilkan_pesan_mempertahankan_isian_dan_tidak_bocor_ke_kartu_pembayaran(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $baru = $this->hariKe(60);

        $this->kirim($pel, $p, ['tanggal_baru' => $baru, 'alasan' => 'pendek'], ikuti: true)
            ->assertOk()
            ->assertSee('Pengajuan belum terkirim')
            ->assertSee('Periksa kembali isian yang ditandai di bawah')
            ->assertSee('Alasan reschedule minimal 10 karakter')
            ->assertSee('!border-red-400', false)
            // old(): isian dipertahankan.
            ->assertSee('value="' . $baru . '"', false)
            ->assertSee('>pendek</textarea>', false)
            // Galat form reschedule tidak boleh memunculkan banner kartu Konfirmasi Pembayaran.
            ->assertDontSee('Konfirmasi belum terkirim')
            ->assertDontSee('Pilih ulang file bukti');

        $this->assertDatabaseCount('pengajuan_reschedule', 0);
    }

    public function test_galat_tanggal_ditampilkan_di_bawah_kolom_tanggal(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['tanggal_baru' => $this->hariKe(10)], ikuti: true)
            ->assertOk()
            ->assertSee('Pengajuan belum terkirim')
            ->assertSee('Tanggal baru harus berada antara')
            ->assertSee('!border-red-400', false)
            ->assertDontSee('Konfirmasi belum terkirim');
    }

    public function test_galat_kelayakan_tampil_di_peringatan_walau_pesanan_selesai(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['status_pemesanan' => 'Selesai']);

        $this->kirim($pel, $p, ikuti: true)
            ->assertOk()
            ->assertSee('Pengajuan belum terkirim')
            ->assertSee('Pesanan ini sudah selesai')
            ->assertDontSee('id="formReschedule"', false);

        $this->assertDatabaseCount('pengajuan_reschedule', 0);
    }
}
