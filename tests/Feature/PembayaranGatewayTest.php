<?php

namespace Tests\Feature;

use App\Models\{Klien, Layanan, NotifikasiPesanan, Pelanggan, Pembayaran, Pemesanan, RiwayatPembayaran, TransaksiPembayaran, WebhookLog};
use App\Services\Gateway\{FakeGateway, GatewayPembayaranInterface, HasilPemrosesan, NotifikasiGateway};
use App\Services\{PelepasanKedaluwarsaService, PembayaranGatewayService};
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Jalur gateway pembayaran VA dinamis (langkah 1): FakeGateway + PembayaranGatewayService + tabel transaksi_pembayaran.
 * Notifikasi dibuat dan ditandatangani FakeGateway lalu masuk lewat PembayaranGatewayService::prosesWebhook(), persis jalur webhook
 * sungguhan tanpa jaringan. Fokus: validasi nominal (ditagih vs dibayar vs tagihan pesanan), masa berlaku (kedaluwarsa_pada dan
 * soft-lock), idempotensi, signature, dan blokir "perlu penawaran". Total biaya uji Rp 10.000.000, DP 50% = Rp 5.000.000.
 */
class PembayaranGatewayTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;
    private int $urutTrx = 0;
    private FakeGateway $gateway;
    private PembayaranGatewayService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ikes.fonnte_token' => null, 'ikes.dp_persen' => 50,
            'pembayaran.gateway.driver' => 'fake', 'pembayaran.gateway.fake.secret' => 'rahasia-tes-lokal',
        ]);
        $this->gateway = new FakeGateway();
        $this->svc = app(PembayaranGatewayService::class);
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

    private function pesanan(?Pelanggan $pel = null, array $o = []): Pemesanan
    {
        $this->urut++;
        $pel ??= $this->pelanggan();
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        return Pemesanan::create(array_merge([
            'kode' => sprintf('IKG-2026-%03d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji',
            'total_biaya' => 10_000_000, 'status_pemesanan' => 'Menunggu Konfirmasi',
        ], $o));
    }

    private function bayarTunai(Pemesanan $p, int $nominal, string $jenis = 'DP'): void
    {
        $p->pembayaran()->create(['jenis_pembayaran' => $jenis, 'metode_bayar' => 'Tunai', 'nominal' => $nominal, 'tanggal_bayar' => today()->toDateString()]);
        $p->refreshPembayaran();
    }

    /** Tagihan VA yang sudah "diterbitkan" FakeGateway (nomor VA dan id transaksi terisi). */
    private function transaksi(Pemesanan $p, array $o = []): TransaksiPembayaran
    {
        $this->urutTrx++;
        $t = TransaksiPembayaran::create(array_merge([
            'pemesanan_id' => $p->id, 'jenis' => 'DP', 'nominal' => 5_000_000, 'bank' => 'BCA', 'gateway' => 'fake',
            'order_id' => "{$p->kode}-DP-{$this->urutTrx}", 'status' => TransaksiPembayaran::MENUNGGU,
            'kedaluwarsa_pada' => now()->addHours(24),
        ], $o));
        $va = $this->gateway->buatVa($t);
        $t->update(['nomor_va' => $va->nomorVa, 'id_transaksi_gateway' => $va->idTransaksiGateway]);

        return $t->refresh();
    }

    /** Kirim notifikasi bertanda tangan lewat jalur webhook. */
    private function webhook(TransaksiPembayaran $t, string $status = NotifikasiGateway::BERHASIL, ?int $nominal = null, ?\DateTimeInterface $dibayar = null): HasilPemrosesan
    {
        $n = $this->gateway->buatNotifikasiTertandatangani($t, $status, $nominal, $dibayar);

        return $this->svc->prosesWebhook($this->gateway, $n['body'], $n['header']);
    }

    private function menungguHarga(Pemesanan $p): void
    {
        $l = Layanan::create(['nama' => 'Wedding Lengkap ' . $p->id, 'kategori' => 'Wedding', 'deskripsi' => 'Paket uji', 'harga' => 10_000_000]);
        $p->detail()->create([
            'layanan_id' => $l->id, 'jumlah' => 1, 'harga_satuan' => 10_000_000, 'subtotal' => 10_000_000,
            'rincian_harga' => ['perlu_penawaran' => true],
        ]);
    }

    private function notifAdmin(): int
    {
        return NotifikasiPesanan::untukAdmin()->where('jenis', NotifikasiPesanan::JENIS_PEMBAYARAN)->count();
    }

    /* ---------- Skema ---------- */

    public function test_skema_memuat_nominal_jenis_dan_kedaluwarsa(): void
    {
        $this->assertTrue(Schema::hasColumns('transaksi_pembayaran', [
            'pemesanan_id', 'jenis', 'nominal', 'bank', 'nomor_va', 'gateway', 'order_id', 'id_transaksi_gateway',
            'status', 'kedaluwarsa_pada', 'dibayar_pada', 'pembayaran_id', 'catatan_tinjau', 'payload_terakhir',
        ]));
        $this->assertTrue(Schema::hasTable('webhook_log'));
        $this->assertTrue(Schema::hasColumn('riwayat_pembayaran', 'sumber'));

        $t = $this->transaksi($this->pesanan(), ['jenis' => 'Pelunasan', 'nominal' => 7_500_000]);
        $this->assertSame('Pelunasan', $t->jenis);
        $this->assertSame(7_500_000, $t->nominal);
        $this->assertTrue($t->kedaluwarsa_pada->isFuture());
    }

    public function test_order_id_dan_id_transaksi_gateway_unik(): void
    {
        $p = $this->pesanan();
        $a = $this->transaksi($p);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->transaksi($p, ['order_id' => $a->order_id]);
    }

    public function test_masa_berlaku_transaksi_dibaca_dari_kedaluwarsa_pada(): void
    {
        $p = $this->pesanan();
        $aktif = $this->transaksi($p, ['kedaluwarsa_pada' => now()->addHour()]);
        $lewat = $this->transaksi($p, ['kedaluwarsa_pada' => now()->subMinute()]);

        $this->assertTrue($aktif->masihAktif());
        $this->assertFalse($aktif->sudahKedaluwarsa());
        $this->assertFalse($lewat->masihAktif());
        $this->assertTrue($lewat->sudahKedaluwarsa());
        $this->assertSame([$aktif->id], TransaksiPembayaran::aktif()->pluck('id')->all());
    }

    /* ---------- FakeGateway dan pemilihan driver ---------- */

    public function test_fake_gateway_menerbitkan_va_deterministik_dengan_kedaluwarsa_yang_sama(): void
    {
        $t = $this->transaksi($this->pesanan());
        $va = $this->gateway->buatVa($t);

        $this->assertSame('8800', substr($va->nomorVa, 0, 4));
        $this->assertSame(15, strlen($va->nomorVa));
        $this->assertSame('FAKE-' . $t->order_id, $va->idTransaksiGateway);
        $this->assertTrue($t->kedaluwarsa_pada->equalTo($va->kedaluwarsaPada));
        $this->gateway->batalkanVa($t);   // tidak melempar
        $this->assertSame('fake', $this->gateway->nama());
    }

    public function test_driver_fake_dipilih_lewat_konfigurasi(): void
    {
        $this->assertInstanceOf(FakeGateway::class, app(GatewayPembayaranInterface::class));
    }

    public function test_driver_off_tidak_menyediakan_gateway(): void
    {
        config(['pembayaran.gateway.driver' => 'off']);

        $this->expectException(RuntimeException::class);
        app(GatewayPembayaranInterface::class);
    }

    public function test_fake_gateway_ditolak_di_produksi(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('produksi');
        app(GatewayPembayaranInterface::class);
    }

    /* ---------- Jalur normal ---------- */

    public function test_va_dp_berhasil_membuat_pembayaran_dan_mengonfirmasi_pesanan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $t = $this->transaksi($p);

        $h = $this->webhook($t);

        $this->assertSame(HasilPemrosesan::DITERIMA, $h->kode);
        $this->assertSame(200, $h->httpStatus());
        $this->assertTrue($h->pesananDikonfirmasi);

        $p->refresh();
        $this->assertSame('DP', $p->status_pembayaran);
        $this->assertSame('Dikonfirmasi', $p->status_pemesanan);   // DP 50% terpenuhi -> otomatis dikonfirmasi
        $this->assertSame(5_000_000, $p->terbayar());

        $bayar = Pembayaran::firstOrFail();
        $this->assertSame('DP', $bayar->jenis_pembayaran);
        $this->assertSame('Transfer', $bayar->metode_bayar);
        $this->assertSame(Pembayaran::KANAL_VA_DINAMIS, $bayar->kanal);
        $this->assertSame(5_000_000, (int) $bayar->nominal);
        $this->assertSame($t->nomor_va, $bayar->referensi);
        $this->assertNull($bayar->admin_id);
        $this->assertNull($bayar->bukti_transaksi);

        $t->refresh();
        $this->assertSame(TransaksiPembayaran::DIBAYAR, $t->status);
        $this->assertSame($bayar->id, (int) $t->pembayaran_id);
        $this->assertNotNull($t->dibayar_pada);

        $riwayat = RiwayatPembayaran::firstOrFail();
        $this->assertNull($riwayat->admin_id);
        $this->assertSame('gateway', $riwayat->sumber);
        $this->assertSame(RiwayatPembayaran::DICATAT, $riwayat->aksi);
        $this->assertSame(Pembayaran::KANAL_VA_DINAMIS, $riwayat->data_baru['kanal']);

        $log = WebhookLog::firstOrFail();
        $this->assertTrue($log->signature_valid);
        $this->assertSame(HasilPemrosesan::DITERIMA, $log->hasil);
        $this->assertSame($t->id, (int) $log->transaksi_pembayaran_id);
        $this->assertSame($t->id_transaksi_gateway, $log->id_transaksi_gateway);

        $this->assertSame(1, NotifikasiPesanan::untukPelanggan($pel->id)->where('jenis', NotifikasiPesanan::JENIS_PEMBAYARAN)->count());
        $this->assertSame(0, $this->notifAdmin());
    }

    public function test_va_pelunasan_berhasil_membuat_status_lunas(): void
    {
        $p = $this->pesanan();
        $this->bayarTunai($p, 5_000_000);
        $t = $this->transaksi($p, ['jenis' => 'Pelunasan', 'nominal' => 5_000_000]);

        $h = $this->webhook($t);

        $this->assertSame(HasilPemrosesan::DITERIMA, $h->kode);
        $this->assertFalse($h->pesananDikonfirmasi);   // sudah Dikonfirmasi sejak DP tunai
        $p->refresh();
        $this->assertSame('Lunas', $p->status_pembayaran);
        $this->assertSame(0, $p->sisa());
    }

    /* ---------- Idempotensi ---------- */

    public function test_notifikasi_yang_sama_dua_kali_tidak_membuat_pembayaran_ganda(): void
    {
        $p = $this->pesanan();
        $t = $this->transaksi($p);

        $this->assertSame(HasilPemrosesan::DITERIMA, $this->webhook($t)->kode);
        $kedua = $this->webhook($t);

        $this->assertSame(HasilPemrosesan::DUPLIKAT, $kedua->kode);
        $this->assertSame(200, $kedua->httpStatus());
        $this->assertSame(1, Pembayaran::count());
        $this->assertSame(1, RiwayatPembayaran::count());
        $this->assertSame(5_000_000, $p->fresh()->terbayar());
        $this->assertSame(2, WebhookLog::count());
    }

    public function test_notifikasi_ulang_setelah_admin_menghapus_pembayaran_tidak_membuat_pembayaran_baru(): void
    {
        $p = $this->pesanan();
        $t = $this->transaksi($p);
        $this->webhook($t);

        // Admin menghapus lunak pembayaran (salah catat); gateway lalu mengirim ulang notifikasi yang sama.
        Pembayaran::firstOrFail()->delete();
        $p->fresh()->refreshPembayaran();

        $this->assertSame(HasilPemrosesan::DUPLIKAT, $this->webhook($t)->kode);
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame(1, Pembayaran::withTrashed()->count());
    }

    /* ---------- Signature dan payload ---------- */

    public function test_signature_salah_ditolak_dan_tidak_mengubah_apa_pun(): void
    {
        $p = $this->pesanan();
        $t = $this->transaksi($p);
        $n = $this->gateway->buatNotifikasiTertandatangani($t);

        // Isi diubah setelah ditandatangani.
        $diubah = str_replace('"nominal":5000000', '"nominal":1', $n['body']);
        $this->assertNotSame($n['body'], $diubah);
        $a = $this->svc->prosesWebhook($this->gateway, $diubah, $n['header']);

        // Header hilang.
        $b = $this->svc->prosesWebhook($this->gateway, $n['body'], []);

        // Ditandatangani dengan rahasia lain.
        $c = $this->svc->prosesWebhook($this->gateway, $n['body'], [FakeGateway::HEADER_SIGNATURE => hash_hmac('sha256', $n['body'], 'rahasia-orang-lain')]);

        foreach ([$a, $b, $c] as $h) {
            $this->assertSame(HasilPemrosesan::SIGNATURE_SALAH, $h->kode);
            $this->assertSame(401, $h->httpStatus());
        }
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $t->fresh()->status);
        $this->assertSame('Belum Bayar', $p->fresh()->status_pembayaran);

        $log = WebhookLog::latest('id')->firstOrFail();
        $this->assertFalse($log->signature_valid);
        $this->assertSame(HasilPemrosesan::SIGNATURE_SALAH, $log->hasil);
        $this->assertSame(3, WebhookLog::count());
    }

    public function test_nama_header_tidak_peka_huruf_besar_kecil(): void
    {
        $t = $this->transaksi($this->pesanan());
        $n = $this->gateway->buatNotifikasiTertandatangani($t);

        $h = $this->svc->prosesWebhook($this->gateway, $n['body'], ['X-Fake-Signature' => [$n['header'][FakeGateway::HEADER_SIGNATURE]]]);

        $this->assertSame(HasilPemrosesan::DITERIMA, $h->kode);
    }

    public function test_payload_tidak_valid_dengan_signature_sah_ditolak_400(): void
    {
        $t = $this->transaksi($this->pesanan());
        $body = json_encode(['id_transaksi' => $t->id_transaksi_gateway, 'order_id' => $t->order_id, 'status' => 'aneh', 'nominal' => 5_000_000]);

        $h = $this->svc->prosesWebhook($this->gateway, $body, [FakeGateway::HEADER_SIGNATURE => $this->gateway->tandatangani($body)]);

        $this->assertSame(HasilPemrosesan::PAYLOAD_TIDAK_VALID, $h->kode);
        $this->assertSame(400, $h->httpStatus());
        $this->assertTrue(WebhookLog::firstOrFail()->signature_valid);
        $this->assertSame(0, Pembayaran::count());
    }

    public function test_transaksi_tidak_dikenal_dijawab_200_tanpa_perubahan(): void
    {
        $this->transaksi($this->pesanan());
        $body = json_encode(['id_transaksi' => 'FAKE-TIDAK-ADA', 'order_id' => 'IKG-9999-DP-1', 'status' => 'berhasil', 'nominal' => 5_000_000, 'dibayar_pada' => now()->toIso8601String()]);

        $h = $this->svc->prosesWebhook($this->gateway, $body, [FakeGateway::HEADER_SIGNATURE => $this->gateway->tandatangani($body)]);

        $this->assertSame(HasilPemrosesan::TIDAK_DIKENAL, $h->kode);
        $this->assertSame(200, $h->httpStatus());
        $this->assertSame(0, Pembayaran::count());
    }

    public function test_id_transaksi_yang_tidak_cocok_dengan_order_dianggap_tidak_dikenal(): void
    {
        $t = $this->transaksi($this->pesanan());
        $body = json_encode(['id_transaksi' => 'FAKE-LAIN', 'order_id' => $t->order_id, 'status' => 'berhasil', 'nominal' => 5_000_000, 'dibayar_pada' => now()->toIso8601String()]);

        $h = $this->svc->prosesWebhook($this->gateway, $body, [FakeGateway::HEADER_SIGNATURE => $this->gateway->tandatangani($body)]);

        $this->assertSame(HasilPemrosesan::TIDAK_DIKENAL, $h->kode);
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $t->fresh()->status);
    }

    /* ---------- Validasi nominal ---------- */

    public function test_nominal_dibayar_berbeda_dari_nominal_ditagih_ditandai_perlu_ditinjau(): void
    {
        $p = $this->pesanan();
        $t = $this->transaksi($p);

        $h = $this->webhook($t, nominal: 4_000_000);

        $this->assertSame(HasilPemrosesan::DITINJAU, $h->kode);
        $t->refresh();
        $this->assertSame(TransaksiPembayaran::PERLU_DITINJAU, $t->status);
        $this->assertStringContainsString('tidak sama dengan nominal ditagih', (string) $t->catatan_tinjau);
        $this->assertNotNull($t->dibayar_pada);
        $this->assertNull($t->pembayaran_id);

        $p->refresh();
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame('Belum Bayar', $p->status_pembayaran);
        $this->assertSame('Menunggu Konfirmasi', $p->status_pemesanan);
        $this->assertSame(1, $this->notifAdmin());

        // Notifikasi ulang tidak menggandakan apa pun, termasuk notifikasi admin.
        $this->assertSame(HasilPemrosesan::DUPLIKAT, $this->webhook($t, nominal: 4_000_000)->kode);
        $this->assertSame(1, $this->notifAdmin());
    }

    public function test_tagihan_yang_tidak_lagi_cocok_dengan_pesanan_ditandai_perlu_ditinjau(): void
    {
        // DP ditagih Rp 4 jt padahal DP kebijakan Rp 5 jt (total pesanan berubah sejak VA terbit).
        $a = $this->pesanan();
        $ta = $this->transaksi($a, ['nominal' => 4_000_000]);
        $this->assertSame(HasilPemrosesan::DITINJAU, $this->webhook($ta)->kode);
        $this->assertStringContainsString('kurang dari kekurangan DP', (string) $ta->fresh()->catatan_tinjau);

        // DP sudah terpenuhi oleh pembayaran lain.
        $b = $this->pesanan();
        $this->bayarTunai($b, 5_000_000);
        $tb = $this->transaksi($b);
        $this->assertSame(HasilPemrosesan::DITINJAU, $this->webhook($tb)->kode);
        $this->assertStringContainsString('DP pesanan sudah terpenuhi', (string) $tb->fresh()->catatan_tinjau);

        // Pelunasan tidak sama dengan sisa tagihan saat ini.
        $c = $this->pesanan();
        $this->bayarTunai($c, 5_000_000);
        $tc = $this->transaksi($c, ['jenis' => 'Pelunasan', 'nominal' => 3_000_000]);
        $this->assertSame(HasilPemrosesan::DITINJAU, $this->webhook($tc)->kode);
        $this->assertStringContainsString('tidak sama dengan sisa tagihan', (string) $tc->fresh()->catatan_tinjau);

        // Nominal melebihi sisa tagihan (pembayaran tunai Rp 7 jt sudah tercatat, sisa Rp 3 jt).
        $d = $this->pesanan();
        $this->bayarTunai($d, 7_000_000);
        $td = $this->transaksi($d);
        $this->assertSame(HasilPemrosesan::DITINJAU, $this->webhook($td)->kode);
        $this->assertStringContainsString('melebihi sisa tagihan', (string) $td->fresh()->catatan_tinjau);

        // Tidak satu pun menambah pembayaran VA.
        $this->assertSame(0, Pembayaran::where('kanal', Pembayaran::KANAL_VA_DINAMIS)->count());
    }

    /* ---------- Masa berlaku VA dan soft-lock ---------- */

    public function test_pembayaran_setelah_kedaluwarsa_pada_ditandai_perlu_ditinjau(): void
    {
        $terlambat = $this->pesanan();
        $tl = $this->transaksi($terlambat, ['kedaluwarsa_pada' => now()->addHour()]);
        $h = $this->webhook($tl, dibayar: now()->addHours(2));
        $this->assertSame(HasilPemrosesan::DITINJAU, $h->kode);
        $this->assertStringContainsString('setelah VA kedaluwarsa', (string) $tl->fresh()->catatan_tinjau);
        $this->assertSame(0, Pembayaran::count());

        $tepatWaktu = $this->pesanan();
        $tt = $this->transaksi($tepatWaktu, ['kedaluwarsa_pada' => now()->addHour()]);
        $this->assertSame(HasilPemrosesan::DITERIMA, $this->webhook($tt, dibayar: now()->addMinutes(30))->kode);
        $this->assertSame(1, Pembayaran::count());
    }

    public function test_notifikasi_kedaluwarsa_menandai_transaksi_dan_pembayaran_susulan_ditinjau(): void
    {
        $p = $this->pesanan();
        $t = $this->transaksi($p);

        $h = $this->webhook($t, NotifikasiGateway::KEDALUWARSA);
        $this->assertSame(HasilPemrosesan::KEDALUWARSA, $h->kode);
        $this->assertSame(TransaksiPembayaran::KEDALUWARSA, $t->fresh()->status);
        $this->assertSame('Belum Bayar', $p->fresh()->status_pembayaran);
        $this->assertSame(0, Pembayaran::count());

        // Dana ternyata masuk pada VA yang sudah berstatus kedaluwarsa: tidak diterima diam-diam, tidak dibuang.
        $susulan = $this->webhook($t);
        $this->assertSame(HasilPemrosesan::DITINJAU, $susulan->kode);
        $this->assertSame(TransaksiPembayaran::PERLU_DITINJAU, $t->fresh()->status);
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame(1, $this->notifAdmin());
    }

    public function test_notifikasi_dibatalkan_menandai_transaksi_dan_tidak_mengubah_pesanan(): void
    {
        $p = $this->pesanan();
        $t = $this->transaksi($p);

        $this->assertSame(HasilPemrosesan::DIBATALKAN, $this->webhook($t, NotifikasiGateway::DIBATALKAN)->kode);

        $this->assertSame(TransaksiPembayaran::DIBATALKAN, $t->fresh()->status);
        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);
        $this->assertSame(0, Pembayaran::count());
    }

    public function test_notifikasi_kedaluwarsa_tidak_membatalkan_transaksi_yang_sudah_dibayar(): void
    {
        $p = $this->pesanan();
        $t = $this->transaksi($p);
        $this->webhook($t);

        $h = $this->webhook($t, NotifikasiGateway::KEDALUWARSA);

        $this->assertSame(HasilPemrosesan::DUPLIKAT, $h->kode);
        $this->assertSame(TransaksiPembayaran::DIBAYAR, $t->fresh()->status);
        $this->assertSame(5_000_000, $p->fresh()->terbayar());
    }

    public function test_notifikasi_menunggu_tidak_mengubah_apa_pun(): void
    {
        $p = $this->pesanan();
        $t = $this->transaksi($p);

        $h = $this->webhook($t, NotifikasiGateway::MENUNGGU);

        $this->assertSame(HasilPemrosesan::MENUNGGU, $h->kode);
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $t->fresh()->status);
        $this->assertSame(0, Pembayaran::count());
    }

    public function test_pesanan_yang_sudah_dilepas_soft_lock_menandai_dana_perlu_ditinjau(): void
    {
        $p = $this->pesanan(null, ['soft_lock_sampai' => now()->subMinute()]);
        $t = $this->transaksi($p, ['kedaluwarsa_pada' => now()->subMinute()]);

        // Pelepasan otomatis berjalan lebih dulu: pesanan dibatalkan dan slot tanggal dilepas.
        $this->assertSame(1, app(PelepasanKedaluwarsaService::class)->lepasSemua());
        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);

        // Pembayaran (dilakukan 2 menit lalu, sebelum VA kedaluwarsa) baru dilaporkan gateway sekarang.
        $h = $this->webhook($t, dibayar: now()->subMinutes(2));

        $this->assertSame(HasilPemrosesan::DITINJAU, $h->kode);
        $this->assertStringContainsString('sudah dibatalkan', (string) $t->fresh()->catatan_tinjau);
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
        $this->assertSame(1, $this->notifAdmin());
    }

    public function test_pembayaran_gateway_yang_tercatat_lebih_dulu_mengunci_pesanan_dari_pelepasan_soft_lock(): void
    {
        $p = $this->pesanan(null, ['soft_lock_sampai' => now()->subMinute()]);
        $t = $this->transaksi($p, ['kedaluwarsa_pada' => now()->subMinute()]);

        // Webhook lebih dulu (dibayar 2 menit lalu, sebelum tenggat): diterima, jadi pesanan terkunci keras.
        $this->assertSame(HasilPemrosesan::DITERIMA, $this->webhook($t, dibayar: now()->subMinutes(2))->kode);

        $this->assertSame(0, Pemesanan::kedaluwarsaSoftLock()->count());
        $this->assertSame(0, app(PelepasanKedaluwarsaService::class)->lepasSemua());
        $this->assertSame('Dikonfirmasi', $p->fresh()->status_pemesanan);
        $this->assertTrue($p->fresh()->terkunciKeras());
    }

    /* ---------- Pesanan batal dan "perlu penawaran" ---------- */

    public function test_pesanan_dibatalkan_admin_tidak_menerima_pembayaran_gateway(): void
    {
        $p = $this->pesanan(null, ['status_pemesanan' => 'Dibatalkan']);
        $t = $this->transaksi($p);

        $h = $this->webhook($t);

        $this->assertSame(HasilPemrosesan::DITINJAU, $h->kode);
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
        $this->assertSame(TransaksiPembayaran::PERLU_DITINJAU, $t->fresh()->status);
    }

    public function test_pesanan_perlu_penawaran_tidak_menerima_pembayaran_gateway(): void
    {
        $p = $this->pesanan();
        $this->menungguHarga($p);
        $t = $this->transaksi($p);

        $h = $this->webhook($t);

        $this->assertSame(HasilPemrosesan::DITINJAU, $h->kode);
        $this->assertStringContainsString('penetapan harga', (string) $t->fresh()->catatan_tinjau);
        $this->assertSame(0, Pembayaran::count());
        $p->refresh();
        $this->assertSame('Belum Bayar', $p->status_pembayaran);
        $this->assertSame('Menunggu Konfirmasi', $p->status_pemesanan);
        $this->assertSame(1, $this->notifAdmin());
    }
}
