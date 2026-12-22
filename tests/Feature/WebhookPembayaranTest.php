<?php

namespace Tests\Feature;

use App\Models\{Pembayaran, TransaksiPembayaran, WebhookLog};
use App\Services\Gateway\{FakeGateway, NotifikasiGateway};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MenyiapkanDataPembayaran;
use Tests\TestCase;

/**
 * Endpoint POST /webhook/pembayaran (HTTP penuh: rute, throttle, controller, signature, webhook_log, aturan bisnis). Aturan bisnisnya
 * sendiri diuji rinci di PembayaranGatewayTest; di sini yang dibuktikan: kontrak HTTP (401/400/200/503/429), isi mentah dipakai untuk
 * signature, idempotensi lewat HTTP, dan rute berada di luar grup 'web' (tanpa session, cookie, CSRF).
 *
 * CATATAN: middleware CSRF dilewati otomatis saat tes berjalan, jadi tes tidak dapat membuktikan pengecualian CSRF. Buktinya ada di
 * tes rute di bawah (rute tidak memakai grup 'web'); periksa juga manual dengan curl, lihat catatan rencana pembayaran.
 */
class WebhookPembayaranTest extends TestCase
{
    use RefreshDatabase;
    use MenyiapkanDataPembayaran;

    private FakeGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanKonfigurasiGateway();
        $this->gateway = new FakeGateway();
    }

    /** Kirim isi MENTAH apa adanya dengan header yang diberikan (nama header gaya HTTP, mis. X-Fake-Signature). */
    private function kirim(string $body, array $header, string $ip = '203.0.113.10'): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $ip];
        foreach ($header as $nama => $nilai) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $nama))] = $nilai;
        }

        return $this->call('POST', '/webhook/pembayaran', [], [], [], $server, $body);
    }

    /** Notifikasi bertanda tangan FakeGateway untuk $t, dikirim lewat HTTP. */
    private function kirimNotifikasi(TransaksiPembayaran $t, string $status = NotifikasiGateway::BERHASIL, ?int $nominal = null, ?\DateTimeInterface $dibayar = null): TestResponse
    {
        $n = $this->gateway->buatNotifikasiTertandatangani($t, $status, $nominal, $dibayar);

        return $this->kirim($n['body'], $n['header']);
    }

    /* ---------- Signature ---------- */

    public function test_signature_valid_diterima_dan_pembayaran_tercatat(): void
    {
        $p = $this->buatPesanan();
        $t = $this->buatTagihan($p);

        $this->kirimNotifikasi($t)->assertOk()->assertExactJson(['status' => 'diterima']);

        $p->refresh();
        $this->assertSame('Dikonfirmasi', $p->status_pemesanan);
        $this->assertSame('DP', $p->status_pembayaran);
        $bayar = Pembayaran::sole();
        $this->assertSame(Pembayaran::KANAL_VA_DINAMIS, $bayar->kanal);
        $this->assertSame(5_000_000, (int) $bayar->nominal);
        $this->assertSame(TransaksiPembayaran::DIBAYAR, $t->fresh()->status);
    }

    public function test_signature_salah_dijawab_401_tanpa_mengubah_apa_pun(): void
    {
        $p = $this->buatPesanan();
        $t = $this->buatTagihan($p);
        $n = $this->gateway->buatNotifikasiTertandatangani($t);

        $this->kirim($n['body'], [FakeGateway::HEADER_SIGNATURE => hash_hmac('sha256', $n['body'], 'rahasia-orang-lain')])
            ->assertStatus(401)->assertExactJson(['status' => 'signature_salah']);

        $this->assertSame(0, Pembayaran::count());
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $t->fresh()->status);
        $this->assertSame('Belum Bayar', $p->fresh()->status_pembayaran);

        $log = WebhookLog::sole();
        $this->assertFalse($log->signature_valid);
        $this->assertSame('signature_salah', $log->hasil);
    }

    public function test_tanpa_header_signature_dijawab_401(): void
    {
        $t = $this->buatTagihan($this->buatPesanan());
        $n = $this->gateway->buatNotifikasiTertandatangani($t);

        $this->kirim($n['body'], [])->assertStatus(401);

        $this->assertSame(0, Pembayaran::count());
    }

    public function test_signature_dihitung_dari_isi_mentah_bukan_dari_json_yang_diurai_ulang(): void
    {
        $t = $this->buatTagihan($this->buatPesanan());
        $n = $this->gateway->buatNotifikasiTertandatangani($t);

        // Isi yang sama secara makna tetapi bentuk byte-nya berbeda (rapi, spasi, baris baru): ditandatangani apa adanya = diterima.
        $rapi = json_encode(json_decode($n['body'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $this->assertNotSame($n['body'], $rapi);

        // Tanda tangan milik isi ringkas dipakai untuk isi yang dirapikan: ditolak, walau datanya identik.
        $this->kirim($rapi, $n['header'])->assertStatus(401);
        $this->assertSame(0, Pembayaran::count());

        // Tanda tangan yang dihitung dari isi rapi itu sendiri: diterima.
        $this->kirim($rapi, [FakeGateway::HEADER_SIGNATURE => $this->gateway->tandatangani($rapi)])
            ->assertOk()->assertExactJson(['status' => 'diterima']);
        $this->assertSame(1, Pembayaran::count());
    }

    /* ---------- Idempotensi ---------- */

    public function test_callback_ganda_idempoten(): void
    {
        $p = $this->buatPesanan();
        $t = $this->buatTagihan($p);

        $this->kirimNotifikasi($t)->assertOk()->assertExactJson(['status' => 'diterima']);
        $this->kirimNotifikasi($t)->assertOk()->assertExactJson(['status' => 'duplikat']);
        $this->kirimNotifikasi($t)->assertOk()->assertExactJson(['status' => 'duplikat']);

        $this->assertSame(1, Pembayaran::count());
        $this->assertSame(5_000_000, $p->fresh()->terbayar());
        $this->assertSame(3, WebhookLog::count());
        $this->assertSame(['diterima', 'duplikat', 'duplikat'], WebhookLog::orderBy('id')->pluck('hasil')->all());
    }

    public function test_callback_ulang_setelah_admin_menghapus_pembayaran_tidak_membuat_pembayaran_baru(): void
    {
        $p = $this->buatPesanan();
        $t = $this->buatTagihan($p);
        $this->kirimNotifikasi($t)->assertOk();

        Pembayaran::sole()->delete();   // admin menghapus lunak catatan pembayaran
        $p->fresh()->refreshPembayaran();

        $this->kirimNotifikasi($t)->assertOk()->assertExactJson(['status' => 'duplikat']);
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame(1, Pembayaran::withTrashed()->count());
    }

    /* ---------- Dana yang tidak boleh diterima otomatis (dijawab 200 agar gateway tidak mengulang) ---------- */

    public function test_pesanan_dibatalkan_ditandai_perlu_ditinjau(): void
    {
        $p = $this->buatPesanan(['status_pemesanan' => 'Dibatalkan']);
        $t = $this->buatTagihan($p);

        $this->kirimNotifikasi($t)->assertOk()->assertExactJson(['status' => 'ditinjau']);

        $this->assertSame(0, Pembayaran::count());
        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
        $t->refresh();
        $this->assertSame(TransaksiPembayaran::PERLU_DITINJAU, $t->status);
        $this->assertStringContainsString('sudah dibatalkan', (string) $t->catatan_tinjau);
    }

    public function test_nominal_tidak_sesuai_ditandai_perlu_ditinjau(): void
    {
        $p = $this->buatPesanan();
        $t = $this->buatTagihan($p);

        $this->kirimNotifikasi($t, nominal: 4_000_000)->assertOk()->assertExactJson(['status' => 'ditinjau']);

        $this->assertSame(0, Pembayaran::count());
        $this->assertSame('Belum Bayar', $p->fresh()->status_pembayaran);
        $t->refresh();
        $this->assertSame(TransaksiPembayaran::PERLU_DITINJAU, $t->status);
        $this->assertStringContainsString('tidak sama dengan nominal ditagih', (string) $t->catatan_tinjau);
    }

    public function test_pesanan_perlu_penawaran_ditandai_perlu_ditinjau(): void
    {
        $p = $this->buatPesanan();
        $this->menungguHarga($p);
        $t = $this->buatTagihan($p);

        $this->kirimNotifikasi($t)->assertOk()->assertExactJson(['status' => 'ditinjau']);

        $this->assertSame(0, Pembayaran::count());
        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);
        $this->assertStringContainsString('penetapan harga', (string) $t->fresh()->catatan_tinjau);
    }

    /* ---------- Isi yang tidak dapat diproses ---------- */

    public function test_isi_tidak_valid_dengan_signature_sah_dijawab_400(): void
    {
        $t = $this->buatTagihan($this->buatPesanan());
        $body = json_encode(['id_transaksi' => $t->id_transaksi_gateway, 'order_id' => $t->order_id, 'status' => 'aneh', 'nominal' => 5_000_000]);

        $this->kirim($body, [FakeGateway::HEADER_SIGNATURE => $this->gateway->tandatangani($body)])
            ->assertStatus(400)->assertExactJson(['status' => 'payload_tidak_valid']);

        $this->assertSame(0, Pembayaran::count());
        $this->assertTrue(WebhookLog::sole()->signature_valid);
    }

    public function test_transaksi_tidak_dikenal_dijawab_200(): void
    {
        $this->buatTagihan($this->buatPesanan());
        $body = json_encode(['id_transaksi' => 'FAKE-TIDAK-ADA', 'order_id' => 'IKG-9999-DP-1', 'status' => 'berhasil', 'nominal' => 5_000_000, 'dibayar_pada' => now()->toIso8601String()]);

        $this->kirim($body, [FakeGateway::HEADER_SIGNATURE => $this->gateway->tandatangani($body)])
            ->assertOk()->assertExactJson(['status' => 'tidak_dikenal']);

        $this->assertSame(0, Pembayaran::count());
    }

    /* ---------- webhook_log ---------- */

    public function test_webhook_log_menyimpan_isi_mentah_dan_hasil_pemrosesan(): void
    {
        $t = $this->buatTagihan($this->buatPesanan());
        $n = $this->gateway->buatNotifikasiTertandatangani($t);

        $this->kirim($n['body'], $n['header'])->assertOk();

        $log = WebhookLog::sole();
        $this->assertSame('fake', $log->gateway);
        $this->assertSame($n['body'], $log->payload);
        $this->assertTrue($log->signature_valid);
        $this->assertSame('diterima', $log->hasil);
        $this->assertSame($t->id, (int) $log->transaksi_pembayaran_id);
        $this->assertSame($t->id_transaksi_gateway, $log->id_transaksi_gateway);
    }

    /* ---------- Rute: metode, gateway nonaktif, di luar grup web, throttle ---------- */

    public function test_hanya_menerima_post(): void
    {
        $this->get('/webhook/pembayaran')->assertStatus(405);
        $this->put('/webhook/pembayaran')->assertStatus(405);
    }

    public function test_gateway_nonaktif_dijawab_503_tanpa_mencatat_apa_pun(): void
    {
        config(['pembayaran.gateway.driver' => 'off']);
        $t = $this->buatTagihan($this->buatPesanan());
        $n = $this->gateway->buatNotifikasiTertandatangani($t);

        $this->kirim($n['body'], $n['header'])->assertStatus(503)->assertExactJson(['status' => 'nonaktif']);

        $this->assertSame(0, WebhookLog::count());
        $this->assertSame(0, Pembayaran::count());
    }

    public function test_rute_di_luar_grup_web_tanpa_cookie_dan_session(): void
    {
        $route = app('router')->getRoutes()->getByName('webhook.pembayaran');
        $this->assertNotNull($route);
        $this->assertSame('webhook/pembayaran', $route->uri());

        $middleware = $route->gatherMiddleware();
        $this->assertContains('throttle:webhook-pembayaran', $middleware);
        $this->assertNotContains('web', $middleware);      // tanpa session, cookie, dan CSRF
        $this->assertNotContains('pelanggan', $middleware);
        $this->assertNotContains('auth', $middleware);

        $t = $this->buatTagihan($this->buatPesanan());
        $respons = $this->kirimNotifikasi($t)->assertOk();
        $this->assertCount(0, $respons->headers->getCookies());
    }

    public function test_pembatas_laju_menjawab_429_setelah_batas_per_menit_terlampaui(): void
    {
        config(['pembayaran.gateway.webhook_per_menit' => 2]);
        $t = $this->buatTagihan($this->buatPesanan());

        $this->kirimNotifikasi($t, NotifikasiGateway::MENUNGGU)->assertOk();
        $this->kirimNotifikasi($t, NotifikasiGateway::MENUNGGU)->assertOk();
        $this->kirimNotifikasi($t, NotifikasiGateway::MENUNGGU)->assertStatus(429);

        $this->assertSame(2, WebhookLog::count());   // permintaan yang dibatasi tidak sampai ke pemrosesan

        // Pembatas dihitung per IP: pengirim lain tidak ikut terblokir.
        $n = $this->gateway->buatNotifikasiTertandatangani($t, NotifikasiGateway::MENUNGGU);
        $this->kirim($n['body'], $n['header'], '198.51.100.7')->assertOk();
    }
}
