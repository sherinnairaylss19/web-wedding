<?php

namespace Tests\Feature;

use App\Models\{Admin, NotifikasiPesanan, Pembayaran, Pemesanan, Pengembalian, RiwayatPembayaran, TransaksiPembayaran};
use App\Services\Gateway\{FakeGateway, HasilPemrosesan};
use App\Services\PembayaranGatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MenyiapkanDataPembayaran;
use Tests\TestCase;

/**
 * Layar admin "Transaksi VA": meninjau dan menindaklanjuti dana berstatus "Perlu Ditinjau" (terima manual, atau tandai dikembalikan),
 * beserta pengaman kanal "VA Dinamis" pada koreksi pembayaran. Total biaya uji Rp 10.000.000, DP 50% = Rp 5.000.000.
 */
class AdminTransaksiPembayaranTest extends TestCase
{
    use RefreshDatabase;
    use MenyiapkanDataPembayaran;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanKonfigurasiGateway();
        $this->admin = Admin::create(['nama' => 'Ike Admin', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']);
    }

    /* ---------- Pembantu ---------- */

    private function masuk(): void
    {
        $this->actingAs($this->admin, 'web');
    }

    /** Transaksi VA yang dananya tertahan (Perlu Ditinjau), dibayar satu jam lalu. */
    private function tahan(Pemesanan $p, array $o = []): TransaksiPembayaran
    {
        return $this->buatTagihan($p, $o + [
            'status' => TransaksiPembayaran::PERLU_DITINJAU,
            'catatan_tinjau' => 'Nominal dibayar tidak sama dengan nominal ditagih.',
            'dibayar_pada' => now()->subHour(),
        ]);
    }

    private function terima(TransaksiPembayaran $t, array $o = [])
    {
        return $this->post(route('admin.transaksi-pembayaran.terima', $t), $o);
    }

    private function kembalikan(TransaksiPembayaran $t, array $o = [])
    {
        return $this->post(route('admin.transaksi-pembayaran.dikembalikan', $t), $o + [
            'tanggal_dikembalikan' => now('Asia/Jakarta')->toDateString(), 'catatan' => 'Transfer BCA ref 123456',
        ]);
    }

    /* ---------- Akses ---------- */

    public function test_tamu_diarahkan_ke_login_admin(): void
    {
        $p = $this->buatPesanan();
        $t = $this->tahan($p);

        $this->get(route('admin.transaksi-pembayaran.index'))->assertRedirect(route('admin.login'));
        $this->post(route('admin.transaksi-pembayaran.terima', $t))->assertRedirect(route('admin.login'));
        $this->post(route('admin.transaksi-pembayaran.dikembalikan', $t))->assertRedirect(route('admin.login'));

        $this->assertSame(TransaksiPembayaran::PERLU_DITINJAU, $t->fresh()->status);
        $this->assertSame(0, Pembayaran::count());
    }

    public function test_transaksi_tidak_ada_dijawab_404(): void
    {
        $this->masuk();

        $this->post(route('admin.transaksi-pembayaran.terima', 99999))->assertNotFound();
        $this->post(route('admin.transaksi-pembayaran.dikembalikan', 99999))->assertNotFound();
    }

    /* ---------- Daftar ---------- */

    public function test_daftar_bawaan_hanya_menampilkan_yang_perlu_ditinjau(): void
    {
        $this->masuk();
        $p1 = $this->buatPesanan();
        $tinjau = $this->tahan($p1);
        $p2 = $this->buatPesanan();
        $menunggu = $this->buatTagihan($p2);

        $this->get(route('admin.transaksi-pembayaran.index'))->assertOk()
            ->assertSee($tinjau->order_id)->assertSee($p1->kode)
            ->assertSee('Alasan ditahan')->assertSee('Nominal dibayar tidak sama dengan nominal ditagih.')
            ->assertSee('Terima manual')->assertSee('Tandai dikembalikan')
            ->assertDontSee($menunggu->order_id);

        $this->get(route('admin.transaksi-pembayaran.index', ['status' => 'semua']))->assertOk()
            ->assertSee($tinjau->order_id)->assertSee($menunggu->order_id);

        $this->get(route('admin.transaksi-pembayaran.index', ['status' => TransaksiPembayaran::MENUNGGU]))->assertOk()
            ->assertSee($menunggu->order_id)->assertDontSee($tinjau->order_id);

        // Status yang tidak dikenal kembali ke antrean bawaan.
        $this->get(route('admin.transaksi-pembayaran.index', ['status' => 'ngawur']))->assertOk()
            ->assertSee($tinjau->order_id)->assertDontSee($menunggu->order_id);
    }

    public function test_pencarian_menyaring_berdasarkan_kode_pesanan_order_dan_nama(): void
    {
        $this->masuk();
        $p1 = $this->buatPesanan();
        $t1 = $this->tahan($p1);
        $p2 = $this->buatPesanan();
        $t2 = $this->tahan($p2);

        $this->get(route('admin.transaksi-pembayaran.index', ['q' => $p2->kode]))->assertOk()
            ->assertSee($t2->order_id)->assertDontSee($t1->order_id);
        $this->get(route('admin.transaksi-pembayaran.index', ['q' => $t1->nomor_va]))->assertOk()
            ->assertSee($t1->order_id)->assertDontSee($t2->order_id);
        $this->get(route('admin.transaksi-pembayaran.index', ['q' => 'Ayu Pratiwi']))->assertOk()
            ->assertSee($t1->order_id)->assertSee($t2->order_id);
    }

    public function test_daftar_kosong_menampilkan_pesan_dan_tanpa_lencana(): void
    {
        $this->masuk();

        $this->get(route('admin.transaksi-pembayaran.index'))->assertOk()
            ->assertSee('Tidak ada transaksi yang perlu ditinjau')
            ->assertDontSee('transaksi VA perlu ditinjau');
    }

    public function test_lencana_sidebar_menghitung_transaksi_perlu_ditinjau(): void
    {
        $this->masuk();
        $this->tahan($this->buatPesanan());
        $this->tahan($this->buatPesanan());
        $this->buatTagihan($this->buatPesanan());   // Menunggu: tidak dihitung

        $this->get(route('admin.transaksi-pembayaran.index'))->assertOk()
            ->assertSee('aria-label="2 transaksi VA perlu ditinjau"', false);
    }

    public function test_tombol_terima_nonaktif_dengan_alasan_bila_pesanan_tidak_bisa_menerima(): void
    {
        $this->masuk();
        $p = $this->buatPesanan(['status_pemesanan' => 'Dibatalkan']);
        $this->tahan($p);

        $this->get(route('admin.transaksi-pembayaran.index'))->assertOk()
            ->assertSee('Pesanan sudah dibatalkan. Pulihkan statusnya')
            ->assertSee('pesanan dibatalkan')
            ->assertSee('disabled', false);
    }

    /* ---------- Terima manual ---------- */

    public function test_terima_manual_mencatat_pembayaran_audit_dan_notifikasi(): void
    {
        $this->masuk();
        $p = $this->buatPesanan();
        $t = $this->tahan($p);
        // VA lain yang masih menunggu memuat nominal lama, sehingga harus ikut ditutup.
        $lain = $this->buatTagihan($p, ['jenis' => 'Pelunasan', 'nominal' => 10_000_000]);

        $this->terima($t, ['catatan' => 'Sesuai mutasi bank'])
            ->assertRedirect(route('admin.transaksi-pembayaran.index'))->assertSessionHas('ok')->assertSessionHasNoErrors();

        $bayar = Pembayaran::sole();
        $this->assertSame(Pembayaran::KANAL_VA_DINAMIS, $bayar->kanal);
        $this->assertSame('Transfer', $bayar->metode_bayar);
        $this->assertSame('DP', $bayar->jenis_pembayaran);
        $this->assertSame(5_000_000, (int) $bayar->nominal);
        $this->assertSame($this->admin->id, (int) $bayar->admin_id);
        $this->assertSame($t->nomor_va, $bayar->referensi);

        $p->refresh();
        $this->assertSame('DP', $p->status_pembayaran);
        $this->assertSame('Dikonfirmasi', $p->status_pemesanan);

        $t->refresh();
        $this->assertSame(TransaksiPembayaran::DIBAYAR, $t->status);
        $this->assertSame($bayar->id, (int) $t->pembayaran_id);
        $this->assertSame($this->admin->id, (int) $t->ditinjau_oleh);
        $this->assertNotNull($t->ditinjau_pada);
        $this->assertSame('Sesuai mutasi bank', $t->catatan_keputusan);
        $this->assertSame('Nominal dibayar tidak sama dengan nominal ditagih.', $t->catatan_tinjau);   // alasan awal tetap tersimpan

        $this->assertSame(TransaksiPembayaran::DIBATALKAN, $lain->fresh()->status);

        $riwayat = RiwayatPembayaran::sole();
        $this->assertSame($this->admin->id, (int) $riwayat->admin_id);
        $this->assertSame('admin', $riwayat->sumber);
        $this->assertSame(RiwayatPembayaran::DICATAT, $riwayat->aksi);
        $this->assertStringContainsString('Sesuai mutasi bank', (string) $riwayat->alasan);

        $this->assertTrue(NotifikasiPesanan::where('pemesanan_id', $p->id)
            ->where('tipe_penerima', NotifikasiPesanan::TIPE_PELANGGAN)->where('judul', 'Pembayaran dicatat')->exists());

        // Daftar: transaksi pindah dari antrean ke Dibayar, lengkap dengan siapa yang memutuskan. (Pesan flash "ok" memuat order_id dan
        // tampil di GET pertama, jadi antrean dicek lewat pesan kosongnya, bukan lewat ketiadaan order_id.)
        $this->get(route('admin.transaksi-pembayaran.index'))->assertSee('Tidak ada transaksi yang perlu ditinjau');
        $this->get(route('admin.transaksi-pembayaran.index', ['status' => TransaksiPembayaran::DIBAYAR]))->assertOk()
            ->assertSee($t->order_id)->assertSee('Diterima manual oleh Ike Admin')->assertSee('Sesuai mutasi bank');
    }

    public function test_terima_manual_ganda_tidak_membuat_pembayaran_kedua(): void
    {
        $this->masuk();
        $p = $this->buatPesanan();
        $t = $this->tahan($p);

        $this->terima($t)->assertSessionHasNoErrors();
        $this->terima($t)->assertSessionHasErrors('transaksi');

        $this->assertSame(1, Pembayaran::count());
        $this->assertSame(5_000_000, $p->fresh()->terbayar());
        $this->assertSame(1, RiwayatPembayaran::count());
    }

    public function test_terima_manual_ditolak_bila_pesanan_tidak_dapat_menerima_pembayaran(): void
    {
        $this->masuk();

        $dibatalkan = $this->buatPesanan(['status_pemesanan' => 'Dibatalkan']);
        $tDibatalkan = $this->tahan($dibatalkan);
        $this->terima($tDibatalkan)->assertSessionHasErrors('transaksi');
        $this->assertStringContainsString('sudah dibatalkan', session('errors')->first('transaksi'));

        $dihapus = $this->buatPesanan();
        $tDihapus = $this->tahan($dihapus);
        $dihapus->delete();
        $this->terima($tDihapus)->assertSessionHasErrors('transaksi');
        $this->assertStringContainsString('sudah dihapus', session('errors')->first('transaksi'));

        $penawaran = $this->buatPesanan();
        $this->menungguHarga($penawaran);
        $tPenawaran = $this->tahan($penawaran);
        $this->terima($tPenawaran)->assertSessionHasErrors('transaksi');
        $this->assertStringContainsString('menunggu penetapan harga', session('errors')->first('transaksi'));

        $lunas = $this->buatPesanan();
        $this->catatTunai($lunas, 10_000_000);
        $tLunas = $this->tahan($lunas);
        $this->terima($tLunas)->assertSessionHasErrors('transaksi');
        $this->assertStringContainsString('sudah lunas', session('errors')->first('transaksi'));

        $kebanyakan = $this->buatPesanan();
        $this->catatTunai($kebanyakan, 8_000_000);   // sisa Rp 2.000.000 < nominal tertahan Rp 5.000.000
        $tKebanyakan = $this->tahan($kebanyakan);
        $this->terima($tKebanyakan)->assertSessionHasErrors('transaksi');
        $this->assertStringContainsString('melebihi sisa tagihan', session('errors')->first('transaksi'));

        // Tidak ada satu pun pembayaran baru; semua transaksi tetap menunggu keputusan.
        $this->assertSame(2, Pembayaran::count());   // hanya dua pembayaran tunai dari persiapan di atas
        foreach ([$tDibatalkan, $tDihapus, $tPenawaran, $tLunas, $tKebanyakan] as $x) {
            $this->assertSame(TransaksiPembayaran::PERLU_DITINJAU, $x->fresh()->status);
        }
    }

    public function test_terima_manual_hanya_untuk_status_perlu_ditinjau(): void
    {
        $this->masuk();
        $p = $this->buatPesanan();
        $menunggu = $this->buatTagihan($p);

        $this->terima($menunggu)->assertSessionHasErrors('transaksi');
        $this->assertStringContainsString('sudah berstatus Menunggu', session('errors')->first('transaksi'));
        $this->assertSame(0, Pembayaran::count());
    }

    /* ---------- Tandai dikembalikan ---------- */

    public function test_tandai_dikembalikan_tidak_menyentuh_pembayaran_pengembalian_dan_laporan(): void
    {
        $this->masuk();
        $p = $this->buatPesanan(['status_pemesanan' => 'Dibatalkan']);
        $t = $this->tahan($p);
        $hariIni = now('Asia/Jakarta')->toDateString();

        $this->kembalikan($t, ['tanggal_dikembalikan' => $hariIni, 'catatan' => 'Transfer BCA ref 123456'])
            ->assertRedirect(route('admin.transaksi-pembayaran.index'))->assertSessionHas('ok')->assertSessionHasNoErrors();

        $t->refresh();
        $this->assertSame(TransaksiPembayaran::DIKEMBALIKAN, $t->status);
        $this->assertSame($hariIni, $t->tanggal_dikembalikan->toDateString());
        $this->assertSame('Transfer BCA ref 123456', $t->catatan_keputusan);
        $this->assertSame($this->admin->id, (int) $t->ditinjau_oleh);
        $this->assertNotNull($t->ditinjau_pada);
        $this->assertNull($t->pembayaran_id);

        // Dana ini tidak pernah jadi pemasukan, jadi tidak ada pembayaran, pengembalian, maupun perubahan status/tagihan.
        $this->assertSame(0, Pembayaran::withTrashed()->count());
        $this->assertSame(0, Pengembalian::count());
        $this->assertSame(0, RiwayatPembayaran::count());
        $this->assertSame(0, $p->fresh()->terbayar());
        $this->assertSame('Belum Bayar', $p->fresh()->status_pembayaran);

        $notif = NotifikasiPesanan::where('pemesanan_id', $p->id)->where('tipe_penerima', NotifikasiPesanan::TIPE_PELANGGAN)
            ->where('judul', 'Dana pembayaran dikembalikan')->firstOrFail();
        $this->assertStringNotContainsString('ref 123456', $notif->pesan);   // catatan internal admin tidak bocor ke pelanggan

        $this->get(route('admin.transaksi-pembayaran.index', ['status' => TransaksiPembayaran::DIKEMBALIKAN]))->assertOk()
            ->assertSee($t->order_id)->assertSee('Ditandai dikembalikan oleh Ike Admin')->assertSee('Transfer BCA ref 123456');
    }

    public function test_tandai_dikembalikan_memvalidasi_tanggal_dan_catatan(): void
    {
        $this->masuk();
        $p = $this->buatPesanan();
        $t = $this->tahan($p, ['dibayar_pada' => now()->subDays(3)]);
        $hariIni = now('Asia/Jakarta')->toDateString();

        $this->kembalikan($t, ['catatan' => ''])->assertSessionHasErrors('catatan');
        $this->kembalikan($t, ['catatan' => 'ok'])->assertSessionHasErrors('catatan');
        $this->kembalikan($t, ['tanggal_dikembalikan' => ''])->assertSessionHasErrors('tanggal_dikembalikan');
        $this->kembalikan($t, ['tanggal_dikembalikan' => 'kemarin'])->assertSessionHasErrors('tanggal_dikembalikan');
        $this->kembalikan($t, ['tanggal_dikembalikan' => now('Asia/Jakarta')->addDay()->toDateString()])->assertSessionHasErrors('tanggal_dikembalikan');
        // Dana baru masuk 3 hari lalu: dikembalikan 10 hari lalu tidak masuk akal.
        $this->kembalikan($t, ['tanggal_dikembalikan' => now('Asia/Jakarta')->subDays(10)->toDateString()])->assertSessionHasErrors('tanggal_dikembalikan');

        $this->assertSame(TransaksiPembayaran::PERLU_DITINJAU, $t->fresh()->status);

        $this->kembalikan($t, ['tanggal_dikembalikan' => $hariIni])->assertSessionHasNoErrors();
        $this->assertSame(TransaksiPembayaran::DIKEMBALIKAN, $t->fresh()->status);
    }

    public function test_tandai_dikembalikan_hanya_dari_perlu_ditinjau_dan_tidak_bisa_diulang(): void
    {
        $this->masuk();
        $p = $this->buatPesanan();
        $menunggu = $this->buatTagihan($p);

        $this->kembalikan($menunggu)->assertSessionHasErrors('transaksi');
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $menunggu->fresh()->status);

        $t = $this->tahan($p);
        $this->kembalikan($t)->assertSessionHasNoErrors();
        $this->kembalikan($t)->assertSessionHasErrors('transaksi');
    }

    /* ---------- Keputusan final ---------- */

    public function test_keputusan_bersifat_final_di_kedua_arah(): void
    {
        $this->masuk();

        $a = $this->buatPesanan();
        $ta = $this->tahan($a);
        $this->terima($ta)->assertSessionHasNoErrors();
        $this->kembalikan($ta)->assertSessionHasErrors('transaksi');
        $this->assertSame(TransaksiPembayaran::DIBAYAR, $ta->fresh()->status);

        $b = $this->buatPesanan();
        $tb = $this->tahan($b);
        $this->kembalikan($tb)->assertSessionHasNoErrors();
        $this->terima($tb)->assertSessionHasErrors('transaksi');
        $this->assertSame(TransaksiPembayaran::DIKEMBALIKAN, $tb->fresh()->status);
        $this->assertSame(0, $b->fresh()->pembayaran()->count());
    }

    /* ---------- Webhook yang diulang setelah keputusan ---------- */

    public function test_webhook_berhasil_yang_diulang_tidak_menghidupkan_kembali_transaksi_dikembalikan_atau_dibayar(): void
    {
        $this->masuk();
        $gateway = new FakeGateway();
        $layanan = app(PembayaranGatewayService::class);

        $a = $this->buatPesanan();
        $ta = $this->tahan($a);
        $this->kembalikan($ta)->assertSessionHasNoErrors();
        $n = $gateway->buatNotifikasiTertandatangani($ta);
        $hasil = $layanan->prosesWebhook($gateway, $n['body'], $n['header']);
        $this->assertSame(HasilPemrosesan::DUPLIKAT, $hasil->kode);
        $this->assertSame(TransaksiPembayaran::DIKEMBALIKAN, $ta->fresh()->status);
        $this->assertSame(0, Pembayaran::count());

        $b = $this->buatPesanan();
        $tb = $this->tahan($b);
        $this->terima($tb)->assertSessionHasNoErrors();
        $n = $gateway->buatNotifikasiTertandatangani($tb);
        $hasil = $layanan->prosesWebhook($gateway, $n['body'], $n['header']);
        $this->assertSame(HasilPemrosesan::DUPLIKAT, $hasil->kode);
        $this->assertSame(TransaksiPembayaran::DIBAYAR, $tb->fresh()->status);
        $this->assertSame(1, Pembayaran::count());   // hanya dari keputusan admin, bukan dari webhook yang diulang
    }

    /* ---------- Pengaman kanal "VA Dinamis" pada koreksi pembayaran ---------- */

    private function koreksi(Pemesanan $p, Pembayaran $b, array $o = [])
    {
        return $this->put(route('admin.pemesanan.pembayaran.update', [$p, $b]), $o + [
            'jenis_pembayaran' => $b->jenis_pembayaran, 'metode_bayar' => 'Transfer', 'nominal' => (int) $b->nominal,
            'tanggal_bayar' => $b->tanggal_bayar->toDateString(), 'catatan' => 'Koreksi catatan', 'alasan_pembayaran' => 'Koreksi uji',
        ]);
    }

    public function test_koreksi_tidak_mengubah_kanal_dan_referensi_pembayaran_va_dinamis(): void
    {
        $this->masuk();
        $p = $this->buatPesanan();
        $t = $this->tahan($p);
        $this->terima($t)->assertSessionHasNoErrors();
        $bayar = Pembayaran::sole();

        // Form koreksi mengirim kanal dan referensi lain: untuk baris VA Dinamis, keduanya diabaikan.
        $this->koreksi($p, $bayar, ['kanal' => Pembayaran::KANAL_MANUAL, 'referensi' => 'DIGANTI-DIAM-DIAM'])->assertSessionHasNoErrors();
        $bayar->refresh();
        $this->assertSame(Pembayaran::KANAL_VA_DINAMIS, $bayar->kanal);
        $this->assertSame($t->nomor_va, $bayar->referensi);
        $this->assertSame('Koreksi catatan', $bayar->catatan);   // kolom lain tetap bisa dikoreksi

        // Kanal kosong (select tidak punya opsi "VA Dinamis") juga tidak menghapusnya.
        $this->koreksi($p, $bayar, ['kanal' => '', 'referensi' => ''])->assertSessionHasNoErrors();
        $this->assertSame(Pembayaran::KANAL_VA_DINAMIS, $bayar->fresh()->kanal);
        $this->assertSame($t->nomor_va, $bayar->fresh()->referensi);
    }

    public function test_koreksi_tidak_boleh_mengubah_metode_pembayaran_va_dinamis_menjadi_tunai(): void
    {
        $this->masuk();
        $p = $this->buatPesanan();
        $this->terima($this->tahan($p))->assertSessionHasNoErrors();
        $bayar = Pembayaran::sole();

        $this->koreksi($p, $bayar, ['metode_bayar' => 'Tunai'])->assertSessionHasErrors('metode_bayar');

        $bayar->refresh();
        $this->assertSame('Transfer', $bayar->metode_bayar);
        $this->assertSame(Pembayaran::KANAL_VA_DINAMIS, $bayar->kanal);
    }

    public function test_koreksi_pembayaran_biasa_tetap_dapat_mengubah_kanal_dan_referensi(): void
    {
        $this->masuk();
        $p = $this->buatPesanan();
        $bayar = $p->pembayaran()->create([
            'jenis_pembayaran' => 'DP', 'metode_bayar' => 'Transfer', 'kanal' => Pembayaran::KANAL_MANUAL, 'referensi' => 'LAMA',
            'nominal' => 5_000_000, 'tanggal_bayar' => today()->toDateString(),
        ]);
        $p->refreshPembayaran();

        $this->koreksi($p, $bayar, ['kanal' => Pembayaran::KANAL_VA, 'referensi' => 'BARU-123'])->assertSessionHasNoErrors();
        $this->assertSame(Pembayaran::KANAL_VA, $bayar->fresh()->kanal);
        $this->assertSame('BARU-123', $bayar->fresh()->referensi);

        $this->koreksi($p, $bayar, ['metode_bayar' => 'Tunai'])->assertSessionHasNoErrors();
        $this->assertNull($bayar->fresh()->kanal);
        $this->assertNull($bayar->fresh()->referensi);
    }
}
