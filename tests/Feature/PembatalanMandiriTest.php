<?php

namespace Tests\Feature;

use App\Models\{Klien, MilestonePesanan, Pelanggan, PengajuanReschedule, Pemesanan};
use App\Services\{AturanPemesananService, PembatalanMandiriService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Tahap 5C-Client: pembatalan mandiri oleh pelanggan di halaman status pesanan (client/status.blade.php).
 *
 * Yang diuji: pembatalan berhasil (status, alasan, waktu, pelaku tersimpan; kuota tanggal terlepas; dana tidak disentuh),
 * semua penolakan (kurang dari H-14, Selesai/Dibatalkan, reschedule menunggu, persiapan lanjutan sudah selesai, alasan atau
 * persetujuan tidak valid), akses tamu dan lintas akun, serta tampilan form / keterangan / status batal beserta escaping XSS.
 *
 * Pesanan uji berlangsung 45 hari lagi (WIB), jadi layak secara bawaan (batas pembatalan H-14).
 */
class PembatalanMandiriTest extends TestCase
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
            'ikes.pemesanan.pembatalan_h_min' => 14, 'ikes.pemesanan.pembatalan_tahap_awal' => 2,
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

    private function pengajuan(Pemesanan $p, ?Pelanggan $pel, string $status = PengajuanReschedule::MENUNGGU): PengajuanReschedule
    {
        return PengajuanReschedule::create([
            'pemesanan_id' => $p->id, 'pelanggan_id' => $pel?->id,
            'tanggal_lama' => $p->tanggal_acara->toDateString(), 'tanggal_baru' => $this->hariKe(60),
            'alasan' => 'Keluarga besar baru dapat hadir pada tanggal tersebut.', 'status' => $status,
        ]);
    }

    /** Tahapan buatan tangan, berurutan: [judul, selesai]. */
    private function tahap(Pemesanan $p, array $baris): void
    {
        foreach (array_values($baris) as $i => [$judul, $selesai]) {
            MilestonePesanan::create([
                'pemesanan_id' => $p->id, 'judul' => $judul, 'urutan' => $i + 1,
                'selesai' => $selesai, 'selesai_pada' => $selesai ? now() : null,
            ]);
        }
    }

    private function payload(array $o = []): array
    {
        return array_merge([
            'alasan_batal' => 'Acara keluarga kami batal diselenggarakan.',
            'paham_batal' => '1',
        ], $o);
    }

    private function urlBatal(Pemesanan $p): string
    {
        return route('pemesanan.batal.store', $p);
    }

    private function urlStatus(Pemesanan $p): string
    {
        return route('pemesanan.status', $p);
    }

    /** Kirim pembatalan sebagai pelanggan, dari halaman status (agar redirect galat kembali ke sana). */
    private function kirim(Pelanggan $pel, Pemesanan $p, array $o = [], bool $ikuti = false)
    {
        $c = $this->actingAs($pel, 'pelanggan')->from($this->urlStatus($p));
        if ($ikuti) {
            $c = $c->followingRedirects();
        }

        return $c->post($this->urlBatal($p), $this->payload($o));
    }

    private function halamanStatus(Pelanggan $pel, Pemesanan $p)
    {
        return $this->actingAs($pel, 'pelanggan')->get($this->urlStatus($p));
    }

    /** Pastikan pesanan tidak berubah sama sekali (tidak ada jejak pembatalan). */
    private function assertTidakDibatalkan(Pemesanan $p, string $statusAwal = 'Menunggu Konfirmasi'): void
    {
        $p->refresh();
        $this->assertSame($statusAwal, $p->status_pemesanan);
        $this->assertNull($p->alasan_batal);
        $this->assertNull($p->dibatalkan_pada);
        $this->assertNull($p->dibatalkan_oleh);
    }

    /* =====================================================================
     *  BERHASIL
     * ===================================================================== */

    public function test_pembatalan_berhasil_menyimpan_status_alasan_waktu_dan_pelaku(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['alasan_batal' => '  Acara keluarga kami batal diselenggarakan.  '])
            ->assertRedirect($this->urlStatus($p) . '#batalkan-pesanan')
            ->assertSessionHas('ok')
            ->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertSame('Dibatalkan', $p->status_pemesanan);
        $this->assertSame('Acara keluarga kami batal diselenggarakan.', $p->alasan_batal);
        $this->assertNotNull($p->dibatalkan_pada);
        $this->assertTrue($p->dibatalkan_pada->greaterThan(now()->subMinutes(2)));
        $this->assertSame(Pemesanan::DIBATALKAN_PELANGGAN, $p->dibatalkan_oleh);
        // Perlakuan dana tetap keputusan admin: pembatalan mandiri tidak menetapkannya.
        $this->assertNull($p->dana_batal);
        // Tanggal acara tidak disentuh.
        $this->assertSame($this->hariKe(45), $p->tanggal_acara->toDateString());
    }

    public function test_pesanan_dikonfirmasi_dengan_tahap_awal_selesai_masih_bisa_dibatalkan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['status_pemesanan' => 'Dikonfirmasi']);
        // "Pesanan diterima" dan "Pesanan dikonfirmasi tim" adalah tahap administrasi, bukan persiapan; tahap ketiga belum selesai.
        $this->tahap($p, [['Pesanan diterima', true], ['Pesanan dikonfirmasi tim', true], ['Konsultasi konsep & tema', false]]);

        $this->kirim($pel, $p)->assertSessionHasNoErrors();

        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
    }

    public function test_batas_h_minus_14_inklusif(): void
    {
        $pel = $this->pelanggan();

        // Acara tepat 14 hari lagi: masih boleh.
        $pas = $this->pesanan($pel, ['tanggal_acara' => $this->hariKe(14)]);
        $this->kirim($pel, $pas)->assertSessionHasNoErrors();
        $this->assertSame('Dibatalkan', $pas->fresh()->status_pemesanan);
    }

    public function test_kuota_tanggal_terlepas_setelah_dibatalkan(): void
    {
        $pel = $this->pelanggan();
        $tgl = $this->hariKe(45);
        $milik = $this->pesanan($pel, ['tanggal_acara' => $tgl]);
        $this->pesanan(null, ['tanggal_acara' => $tgl]);
        $this->pesanan(null, ['tanggal_acara' => $tgl]);
        $aturan = app(AturanPemesananService::class);

        // Sebelum: 3 dari 3 terpakai, tanggal penuh.
        $this->assertSame(0, $aturan->kuotaTersisa($tgl));
        $this->assertContains($tgl, $aturan->tanggalPenuhDalamJendela());

        $this->kirim($pel, $milik)->assertSessionHasNoErrors();

        // Sesudah: satu slot terbebas dan tanggal tidak lagi penuh.
        $this->assertSame(1, $aturan->kuotaTersisa($tgl));
        $this->assertNotContains($tgl, $aturan->tanggalPenuhDalamJendela());
        $this->assertSame(2, $aturan->jumlahPadaTanggal($tgl));
    }

    public function test_setelah_dibatalkan_akun_tidak_lagi_punya_pemesanan_aktif_dan_pesanan_lain_tidak_terpengaruh(): void
    {
        config(['ikes.pemesanan.satu_pemesanan_aktif' => true]);
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $lain = $this->pesanan($this->pelanggan());

        $this->assertTrue($pel->pemesanan()->aktif()->exists());

        $this->kirim($pel, $p)->assertSessionHasNoErrors();

        $this->assertFalse($pel->pemesanan()->aktif()->exists());   // boleh memesan lagi
        $this->assertTidakDibatalkan($lain);                          // pesanan akun lain tidak tersentuh
    }

    public function test_pembatalan_kedua_ditolak_dan_tidak_menimpa_jejak_pertama(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['alasan_batal' => 'Alasan pertama yang lengkap.'])->assertSessionHasNoErrors();
        $waktu = $p->fresh()->dibatalkan_pada;

        $this->kirim($pel, $p, ['alasan_batal' => 'Alasan kedua yang berbeda.'])->assertSessionHasErrors('pembatalan');
        $this->assertStringContainsString('sudah dibatalkan', session('errors')->first('pembatalan'));

        $p->refresh();
        $this->assertSame('Alasan pertama yang lengkap.', $p->alasan_batal);
        $this->assertTrue($waktu->equalTo($p->dibatalkan_pada));
    }

    /* =====================================================================
     *  PENOLAKAN: syarat kelayakan
     * ===================================================================== */

    public function test_kurang_dari_h_minus_14_ditolak(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['tanggal_acara' => $this->hariKe(13)]);

        $this->kirim($pel, $p)
            ->assertRedirect($this->urlStatus($p))
            ->assertSessionHasErrors('pembatalan');
        $this->assertStringContainsString('H-14', session('errors')->first('pembatalan'));
        $this->assertStringContainsString('admin', session('errors')->first('pembatalan'));

        $this->assertTidakDibatalkan($p);
    }

    public function test_batas_h_min_mengikuti_konfigurasi(): void
    {
        config(['ikes.pemesanan.pembatalan_h_min' => 30]);
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['tanggal_acara' => $this->hariKe(20)]);

        $this->kirim($pel, $p)->assertSessionHasErrors('pembatalan');
        $this->assertStringContainsString('H-30', session('errors')->first('pembatalan'));
        $this->assertTidakDibatalkan($p);
    }

    public function test_pesanan_selesai_atau_sudah_dibatalkan_ditolak(): void
    {
        $pel = $this->pelanggan();

        foreach (['Selesai' => 'sudah selesai', 'Dibatalkan' => 'sudah dibatalkan'] as $status => $kata) {
            $p = $this->pesanan($pel, ['status_pemesanan' => $status]);

            $this->kirim($pel, $p)
                ->assertRedirect($this->urlStatus($p))
                ->assertSessionHasErrors('pembatalan');
            $this->assertStringContainsString($kata, session('errors')->first('pembatalan'));

            $this->assertTidakDibatalkan($p, $status);
        }
    }

    public function test_ada_reschedule_menunggu_ditolak_dan_setelah_diproses_boleh(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $r = $this->pengajuan($p, $pel);

        $this->kirim($pel, $p)->assertSessionHasErrors('pembatalan');
        $this->assertStringContainsString('pengajuan reschedule yang menunggu', session('errors')->first('pembatalan'));
        $this->assertTidakDibatalkan($p);

        // Pengajuan yang sudah diproses (ditolak) tidak lagi menghalangi.
        $r->update(['status' => PengajuanReschedule::DITOLAK]);
        $this->kirim($pel, $p)->assertSessionHasNoErrors();
        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
    }

    public function test_tahapan_persiapan_lanjutan_yang_selesai_menolak_pembatalan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['status_pemesanan' => 'Dikonfirmasi']);
        $this->tahap($p, [
            ['Pesanan diterima', true], ['Pesanan dikonfirmasi tim', true],
            ['Konsultasi konsep & tema', true], ['Pemilihan dekorasi & rias', false],
        ]);

        $this->kirim($pel, $p)->assertRedirect($this->urlStatus($p))->assertSessionHasErrors('pembatalan');
        $galat = session('errors')->first('pembatalan');
        $this->assertStringContainsString('Persiapan acara Anda sudah berjalan', $galat);
        $this->assertStringContainsString('Konsultasi konsep & tema', $galat);
        $this->assertStringContainsString('admin', $galat);

        $this->assertTidakDibatalkan($p, 'Dikonfirmasi');
    }

    public function test_tahap_awal_mengikuti_konfigurasi_dan_dihitung_menurut_urutan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['status_pemesanan' => 'Dikonfirmasi']);
        $this->tahap($p, [['Pesanan diterima', true], ['Pesanan dikonfirmasi tim', true], ['Tahap Tiga', false]]);

        // Bawaan 2 tahap awal: lolos. Dengan 1 tahap awal, "dikonfirmasi tim" dihitung sebagai persiapan: ditolak.
        config(['ikes.pemesanan.pembatalan_tahap_awal' => 1]);
        $this->kirim($pel, $p)->assertSessionHasErrors('pembatalan');
        $this->assertStringContainsString('Pesanan dikonfirmasi tim', session('errors')->first('pembatalan'));
        $this->assertTidakDibatalkan($p, 'Dikonfirmasi');

        config(['ikes.pemesanan.pembatalan_tahap_awal' => 2]);
        $this->kirim($pel, $p)->assertSessionHasNoErrors();
        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
    }

    public function test_tahapan_judul_diubah_admin_tetap_dinilai_menurut_posisi(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        // Judul tahapan awal diganti admin; tahap ketiga yang selesai tetap menandakan persiapan berjalan.
        $this->tahap($p, [['Judul bebas A', true], ['Judul bebas B', true], ['Judul bebas C', true]]);

        $this->kirim($pel, $p)->assertSessionHasErrors('pembatalan');
        $this->assertTidakDibatalkan($p);
    }

    public function test_pesanan_tanpa_tahapan_tetap_bisa_dibatalkan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);   // pesanan lama: belum punya baris milestone
        $this->assertSame(0, $p->milestone()->count());

        $this->kirim($pel, $p)->assertSessionHasNoErrors();

        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
    }

    /* =====================================================================
     *  PENOLAKAN: isian tidak valid
     * ===================================================================== */

    public function test_alasan_dan_persetujuan_tidak_valid_ditolak_tanpa_menyimpan_apa_pun(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $kasus = [
            'alasan kosong' => [['alasan_batal' => null], ['alasan_batal']],
            'alasan hanya spasi' => [['alasan_batal' => '            '], ['alasan_batal']],
            'alasan terlalu pendek' => [['alasan_batal' => 'pendek'], ['alasan_batal']],
            'alasan terlalu panjang' => [['alasan_batal' => str_repeat('a', 501)], ['alasan_batal']],
            'alasan bukan teks' => [['alasan_batal' => ['x']], ['alasan_batal']],
            'persetujuan tidak dicentang' => [['paham_batal' => null], ['paham_batal']],
            'semua kosong' => [['alasan_batal' => null, 'paham_batal' => null], ['alasan_batal', 'paham_batal']],
        ];

        foreach ($kasus as $nama => [$isian, $kunci]) {
            $this->kirim($pel, $p, $isian)
                ->assertRedirect($this->urlStatus($p))
                ->assertSessionHasErrors($kunci);
            $this->assertTidakDibatalkan($p);
        }
    }

    public function test_alasan_di_batas_panjang_diterima(): void
    {
        $pel = $this->pelanggan();
        $min = $this->pesanan($pel, ['tanggal_acara' => $this->hariKe(45)]);
        $maks = $this->pesanan($pel, ['tanggal_acara' => $this->hariKe(46)]);

        $this->kirim($pel, $min, ['alasan_batal' => str_repeat('a', 10)])->assertSessionHasNoErrors();
        $this->kirim($pel, $maks, ['alasan_batal' => str_repeat('b', 500)])->assertSessionHasNoErrors();

        $this->assertSame(str_repeat('b', 500), $maks->fresh()->alasan_batal);
    }

    /* =====================================================================
     *  AKSES: tamu dan lintas akun
     * ===================================================================== */

    public function test_tamu_diarahkan_ke_login_dan_tidak_membatalkan(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $this->post($this->urlBatal($p), $this->payload())->assertRedirect(route('pelanggan.login'));
        // Kode yang tidak ada diperlakukan sama: tamu tidak bisa membedakan kode yang ada dan tidak ada.
        $this->post(route('pemesanan.batal.store', 'IKG-2000-999'), $this->payload())->assertRedirect(route('pelanggan.login'));
        // Halaman status (tempat form berada) juga tertutup bagi tamu.
        $this->get($this->urlStatus($p))->assertRedirect(route('pelanggan.login'));

        $this->assertTidakDibatalkan($p);
    }

    public function test_pelanggan_lain_ditolak_403_dan_pesanan_tidak_berubah(): void
    {
        $pemilik = $this->pelanggan();
        $penyusup = $this->pelanggan();
        $p = $this->pesanan($pemilik);

        $this->kirim($penyusup, $p)->assertForbidden();
        // 403 datang SEBELUM validasi: isian kosong pun tidak membocorkan apa-apa tentang pesanan orang lain.
        $this->kirim($penyusup, $p, ['alasan_batal' => null, 'paham_batal' => null])->assertForbidden();
        // Halaman status pesanan orang lain juga 403, jadi form pembatalannya tidak terlihat.
        $this->halamanStatus($penyusup, $p)->assertForbidden();

        $this->assertTidakDibatalkan($p);
    }

    public function test_pesanan_tanpa_akun_dan_kode_tidak_ada_mendapat_403_yang_sama(): void
    {
        $pel = $this->pelanggan();
        $lama = $this->pesanan(null);

        $this->kirim($pel, $lama)->assertForbidden();
        $this->actingAs($pel, 'pelanggan')->post(route('pemesanan.batal.store', 'IKG-2000-999'), $this->payload())->assertForbidden();

        $this->assertTidakDibatalkan($lama);
    }

    public function test_service_menolak_pelanggan_yang_bukan_pemilik_walau_dipanggil_langsung(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $asing = $this->pelanggan();

        try {
            app(PembatalanMandiriService::class)->batalkan($p, $asing, 'Alasan yang cukup panjang.');
            $this->fail('Pelanggan yang bukan pemilik seharusnya ditolak.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertTidakDibatalkan($p);
    }

    public function test_service_menegakkan_panjang_alasan_walau_dipanggil_langsung(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        try {
            app(PembatalanMandiriService::class)->batalkan($p, $pel, 'pendek');
        } finally {
            $this->assertTidakDibatalkan($p);
        }
    }

    /* =====================================================================
     *  TAMPILAN: client/status.blade.php
     * ===================================================================== */

    public function test_status_menampilkan_form_pembatalan_untuk_pesanan_layak(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('id="batalkan-pesanan"', false)
            ->assertSee('Batalkan Pesanan')
            ->assertSee('id="formBatal"', false)
            ->assertSee('action="' . $this->urlBatal($p) . '"', false)
            ->assertSee('name="_token"', false)
            ->assertSee('name="alasan_batal"', false)
            ->assertSee('name="paham_batal"', false)
            ->assertSee('H-14')
            ->assertSee('Batalkan Pesanan Saya')
            ->assertSee('confirm(', false)                              // konfirmasi sadar sebelum mengirim
            ->assertSee('Saya memahami bahwa pembatalan ini bersifat final')
            ->assertDontSee('Pesanan ini telah dibatalkan')
            ->assertDontSee('Hubungi Admin via WhatsApp');
    }

    public function test_acara_terlalu_dekat_menampilkan_keterangan_tanpa_form(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['tanggal_acara' => $this->hariKe(10)]);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Batalkan Pesanan')
            ->assertSee('Pembatalan mandiri hanya dapat dilakukan paling lambat H-14')
            ->assertSee('Jadwal Anda sudah terlalu dekat')
            ->assertSee('Hubungi Admin via WhatsApp')
            ->assertDontSee('id="formBatal"', false)
            ->assertDontSee('Batalkan Pesanan Saya');
    }

    public function test_reschedule_menunggu_menampilkan_keterangan_tanpa_form_pembatalan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->pengajuan($p, $pel);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Masih ada pengajuan reschedule yang menunggu tanggapan tim kami')
            ->assertSee('Hubungi Admin via WhatsApp')
            ->assertDontSee('id="formBatal"', false)
            ->assertDontSee('Batalkan Pesanan Saya');
    }

    public function test_persiapan_berjalan_menampilkan_keterangan_koordinasi_dengan_admin(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['status_pemesanan' => 'Dikonfirmasi']);
        $this->tahap($p, [['Pesanan diterima', true], ['Pesanan dikonfirmasi tim', true], ['Konsultasi konsep & tema', true], ['Tahap Empat', false]]);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Persiapan acara Anda sudah berjalan')
            // Judul tahapan dari admin selalu ter-escape: "&" tampil sebagai entitas HTML.
            ->assertSee(e('Konsultasi konsep & tema'), false)
            ->assertSee('berkoordinasi dengan admin kami lewat WhatsApp')
            ->assertSee('Hubungi Admin via WhatsApp')
            ->assertDontSee('id="formBatal"', false);
    }

    public function test_pesanan_selesai_menampilkan_keterangan_tanpa_form_dan_tanpa_tombol_wa(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['status_pemesanan' => 'Selesai']);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Batalkan Pesanan')
            ->assertSee('Pesanan ini sudah selesai, sehingga tidak dapat dibatalkan lagi.')
            ->assertDontSee('id="formBatal"', false)
            ->assertDontSee('Hubungi Admin via WhatsApp');
    }

    public function test_pesanan_dibatalkan_menampilkan_status_alasan_dan_waktu_wib_dengan_escape(): void
    {
        $pel = $this->pelanggan();
        $alasan = '<script>alert("x")</script> Ada <b>keperluan</b> keluarga';
        $p = $this->pesanan($pel, [
            'status_pemesanan' => 'Dibatalkan', 'alasan_batal' => $alasan,
            'dibatalkan_pada' => '2026-11-30 03:15:00', 'dibatalkan_oleh' => Pemesanan::DIBATALKAN_PELANGGAN,
        ]);
        $waktu = $p->fresh()->dibatalkan_pada->copy()->timezone('Asia/Jakarta')->translatedFormat('l, j F Y, H:i') . ' WIB';

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Pesanan ini telah dibatalkan atas permintaan Anda')
            ->assertSee('Waktu pembatalan')
            ->assertSee($waktu)
            ->assertSee('Alasan pembatalan')
            // Alasan dari pelanggan selalu ter-escape (XSS).
            ->assertSee(e($alasan), false)
            ->assertDontSee('<script>alert("x")</script>', false)
            ->assertDontSee('<b>keperluan</b>', false)
            ->assertDontSee('id="formBatal"', false)
            ->assertDontSee('Batalkan Pesanan Saya');
    }

    public function test_pesanan_dibatalkan_admin_tanpa_alasan_menampilkan_status_tanpa_rincian_kosong(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['status_pemesanan' => 'Dibatalkan']);   // dibatalkan lewat panel admin / data lama

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Pesanan ini telah dibatalkan')
            ->assertDontSee('atas permintaan Anda')
            ->assertDontSee('Waktu pembatalan')
            ->assertDontSee('Alasan pembatalan')
            ->assertDontSee('id="formBatal"', false);
    }

    public function test_pembatalan_berhasil_menampilkan_pesan_dan_status_batal_setelah_redirect(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['alasan_batal' => 'Gedung yang kami pilih ternyata tidak tersedia.'], ikuti: true)
            ->assertOk()
            ->assertSee('Pesanan Anda berhasil dibatalkan')
            ->assertSee('Pesanan ini telah dibatalkan atas permintaan Anda')
            ->assertSee('Gedung yang kami pilih ternyata tidak tersedia.')
            ->assertSee('WIB')
            ->assertDontSee('id="formBatal"', false);
    }

    public function test_galat_validasi_menampilkan_pesan_mempertahankan_isian_dan_tidak_bocor_ke_kartu_lain(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['alasan_batal' => 'pendek', 'paham_batal' => null], ikuti: true)
            ->assertOk()
            ->assertSee('Pembatalan belum berhasil')
            ->assertSee('Periksa kembali isian yang ditandai di bawah')
            ->assertSee('Alasan pembatalan minimal 10 karakter')
            ->assertSee('Centang pernyataan persetujuan')
            ->assertSee('!border-red-400', false)
            // old(): isian dipertahankan, dan form tetap tampil agar bisa diperbaiki.
            ->assertSee('>pendek</textarea>', false)
            ->assertSee('id="formBatal"', false)
            // Galat form pembatalan tidak memunculkan banner kartu reschedule maupun pembayaran.
            ->assertDontSee('Pengajuan belum terkirim')
            ->assertDontSee('Konfirmasi belum terkirim');

        $this->assertTidakDibatalkan($p);
    }

    public function test_galat_kelayakan_tampil_sebagai_peringatan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['tanggal_acara' => $this->hariKe(5)]);

        $this->kirim($pel, $p, ikuti: true)
            ->assertOk()
            ->assertSee('Pembatalan belum berhasil')
            ->assertSee('Pembatalan mandiri hanya dapat dilakukan paling lambat H-14')
            ->assertDontSee('id="formBatal"', false);

        $this->assertTidakDibatalkan($p);
    }

    public function test_kartu_pembatalan_tidak_mengganggu_fitur_lain_di_halaman_status(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Batalkan Pesanan')
            ->assertSee('Konfirmasi Pembayaran')                       // pembayaran 4A tetap ada
            ->assertSee('id="formKonfirmasi"', false)
            ->assertSee('Ajukan Reschedule')                           // reschedule 5C tetap ada
            ->assertSee('id="formReschedule"', false)
            ->assertSee('Kesiapan Acara')                              // checklist 5F tetap ada
            ->assertSee('Ingin Mengubah Pesanan?');
    }
}
