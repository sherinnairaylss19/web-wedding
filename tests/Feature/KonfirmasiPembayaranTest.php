<?php

namespace Tests\Feature;

use App\Models\{Admin, Klien, KonfirmasiPembayaran, Layanan, Pelanggan, Pembayaran, Pemesanan, RiwayatPembayaran};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Konfirmasi pembayaran: pelanggan mengirim bukti transfer untuk pesanannya (login + kepemilikan), admin memverifikasi.
 * Konfirmasi belum dihitung sebagai pembayaran; hanya setelah diterima admin baris Pembayaran dibuat dan status
 * DP/Lunas dihitung ulang. Total biaya uji Rp 10.000.000, DP 50% = Rp 5.000.000.
 */
class KonfirmasiPembayaranTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null, 'ikes.dp_persen' => 50]);
        Storage::fake('local');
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

    private function admin(): Admin
    {
        return Admin::create(['nama' => 'Ike', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']);
    }

    /** $pel null = pesanan lama tanpa akun. */
    private function pesanan(?Pelanggan $pel, array $o = []): Pemesanan
    {
        $this->urut++;
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        return Pemesanan::create(array_merge([
            'kode' => sprintf('IKG-2026-%03d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel?->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji',
            'total_biaya' => 10_000_000, 'status_pemesanan' => 'Menunggu Konfirmasi',
        ], $o));
    }

    /** PNG 1x1 yang valid, supaya aturan 'image' lolos tanpa ekstensi GD. */
    private function bukti(string $nama = 'bukti.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nama, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        ));
    }

    private function payload(array $o = []): array
    {
        return array_merge([
            'jenis_pembayaran' => 'DP', 'kanal' => Pembayaran::KANAL_MANUAL, 'nominal' => 5_000_000,
            'tanggal_bayar' => now('Asia/Jakarta')->toDateString(), 'bukti_transfer' => $this->bukti(),
            'catatan' => 'Transfer atas nama Ayu',
        ], $o);
    }

    private function urlKirim(Pemesanan $p): string
    {
        return route('pemesanan.konfirmasi.store', $p);
    }

    /** Kirim konfirmasi sebagai pelanggan. */
    private function kirim(Pelanggan $pel, Pemesanan $p, array $o = [])
    {
        return $this->actingAs($pel, 'pelanggan')->post($this->urlKirim($p), $this->payload($o));
    }

    /** Konfirmasi yang sudah ada langsung lewat model (untuk menguji sisi admin). */
    private function konfirmasi(Pemesanan $p, ?Pelanggan $pel, array $o = []): KonfirmasiPembayaran
    {
        return KonfirmasiPembayaran::create(array_merge([
            'pemesanan_id' => $p->id, 'pelanggan_id' => $pel?->id, 'jenis_pembayaran' => 'DP',
            'kanal' => Pembayaran::KANAL_MANUAL, 'nominal' => 5_000_000, 'tanggal_bayar' => today()->toDateString(),
            'status' => KonfirmasiPembayaran::MENUNGGU,
        ], $o));
    }

    private function terimaUrl(Pemesanan $p, KonfirmasiPembayaran $k): string
    {
        return route('admin.pemesanan.konfirmasi.terima', [$p, $k]);
    }

    private function tolakUrl(Pemesanan $p, KonfirmasiPembayaran $k): string
    {
        return route('admin.pemesanan.konfirmasi.tolak', [$p, $k]);
    }

    /* ---------- Tamu ---------- */

    public function test_tamu_diarahkan_ke_login_pelanggan_dengan_tujuan_kembali(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $this->post($this->urlKirim($p), $this->payload())
            ->assertRedirect(route('pelanggan.login'))
            ->assertSessionHas('pelanggan.intended', route('pemesanan.status', $p))
            ->assertSessionHas('info', 'Silakan login untuk mengirim konfirmasi pembayaran.');

        // Kode yang tidak ada diperlakukan sama: tamu tidak bisa membedakan kode yang ada dan tidak ada.
        $this->post(route('pemesanan.konfirmasi.store', 'IKG-2000-999'), $this->payload())->assertRedirect(route('pelanggan.login'));

        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
    }

    public function test_tamu_tidak_bisa_memakai_rute_admin_konfirmasi(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $k = $this->konfirmasi($p, null);

        $this->post($this->terimaUrl($p, $k))->assertRedirect(route('admin.login'));
        $this->post($this->tolakUrl($p, $k), ['alasan_tolak' => 'x'])->assertRedirect(route('admin.login'));
        $this->get(route('admin.konfirmasi.bukti', $k))->assertRedirect(route('admin.login'));

        $this->assertSame(KonfirmasiPembayaran::MENUNGGU, $k->fresh()->status);
        $this->assertDatabaseCount('pembayaran', 0);
    }

    /* ---------- Otorisasi lintas akun ---------- */

    public function test_pelanggan_tidak_bisa_mengirim_konfirmasi_untuk_pesanan_akun_lain(): void
    {
        $pemilik = $this->pelanggan();
        $lain = $this->pelanggan();
        $p = $this->pesanan($pemilik);
        $lama = $this->pesanan(null);   // pesanan lama tanpa akun

        // Akun lain, pesanan lama tanpa akun, dan kode tidak ada: semuanya 403 yang sama (tidak bisa ditebak lewat 404).
        $this->kirim($lain, $p)->assertForbidden();
        $this->kirim($pemilik, $lama)->assertForbidden();
        $this->actingAs($pemilik, 'pelanggan')->post(route('pemesanan.konfirmasi.store', 'IKG-2000-999'), $this->payload())->assertForbidden();
        // Huruf kecil tidak membuka pesanan orang lain.
        $this->actingAs($lain, 'pelanggan')->post(route('pemesanan.konfirmasi.store', strtolower($p->kode)), $this->payload())->assertForbidden();

        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_otorisasi_dicek_sebelum_validasi(): void
    {
        $p = $this->pesanan($this->pelanggan());

        // Payload kosong dari akun lain tetap 403, bukan 422: galat validasi tidak membocorkan keberadaan pesanan.
        $this->actingAs($this->pelanggan(), 'pelanggan')->post($this->urlKirim($p), [])->assertForbidden();
    }

    public function test_pelanggan_tidak_bisa_masuk_rute_admin(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $k = $this->konfirmasi($p, $pel);

        // actingAs(..., 'pelanggan') ikut menjadikan 'pelanggan' guard bawaan selama test; kembalikan ke 'web' (guard admin)
        // seperti di aplikasi sungguhan, tempat akun pelanggan tidak pernah dikenali oleh middleware 'auth' admin.
        $this->actingAs($pel, 'pelanggan');
        $this->app['auth']->shouldUse('web');

        $this->post($this->terimaUrl($p, $k))->assertRedirect(route('admin.login'));
        $this->post($this->tolakUrl($p, $k), ['alasan_tolak' => 'x'])->assertRedirect(route('admin.login'));
        $this->get(route('admin.konfirmasi.bukti', $k))->assertRedirect(route('admin.login'));

        $this->assertSame(KonfirmasiPembayaran::MENUNGGU, $k->fresh()->status);
        $this->assertDatabaseCount('pembayaran', 0);
    }

    /* ---------- Pengiriman konfirmasi ---------- */

    public function test_pemilik_mengirim_konfirmasi_dan_belum_dihitung_sebagai_pembayaran(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['referensi' => 'REF-001'])
            ->assertRedirect(route('pemesanan.status', $p))->assertSessionHas('ok')->assertSessionHasNoErrors();

        $k = KonfirmasiPembayaran::firstOrFail();
        $this->assertSame($p->id, (int) $k->pemesanan_id);
        $this->assertSame($pel->id, (int) $k->pelanggan_id);
        $this->assertSame('DP', $k->jenis_pembayaran);
        $this->assertSame(Pembayaran::KANAL_MANUAL, $k->kanal);
        $this->assertSame(5_000_000, (int) $k->nominal);
        $this->assertSame('REF-001', $k->referensi);
        $this->assertSame('Transfer atas nama Ayu', $k->catatan);
        $this->assertSame(KonfirmasiPembayaran::MENUNGGU, $k->status);
        $this->assertNull($k->pembayaran_id);

        // Bukti tersimpan di disk privat.
        $this->assertNotNull($k->bukti_transfer);
        Storage::disk('local')->assertExists($k->bukti_transfer);

        // Belum ada pembayaran: terbayar, status DP/Lunas, dan status pesanan tidak berubah.
        $p->refresh();
        $this->assertSame(0, $p->terbayar());
        $this->assertSame('Belum Bayar', $p->status_pembayaran);
        $this->assertSame('Menunggu Konfirmasi', $p->status_pemesanan);
        $this->assertDatabaseCount('pembayaran', 0);
    }

    public function test_kode_huruf_kecil_milik_sendiri_tetap_dikenali(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->actingAs($pel, 'pelanggan')->post(route('pemesanan.konfirmasi.store', strtolower($p->kode)), $this->payload())
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('konfirmasi_pembayaran', 1);
    }

    public function test_virtual_account_cukup_dengan_referensi_tanpa_bukti(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['kanal' => Pembayaran::KANAL_VA, 'referensi' => '8077 1234 5678', 'bukti_transfer' => null])
            ->assertSessionHasNoErrors();

        $k = KonfirmasiPembayaran::firstOrFail();
        $this->assertSame(Pembayaran::KANAL_VA, $k->kanal);
        $this->assertSame('8077 1234 5678', $k->referensi);
        $this->assertNull($k->bukti_transfer);
    }

    public function test_virtual_account_tanpa_referensi_dan_tanpa_bukti_ditolak(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['kanal' => Pembayaran::KANAL_VA, 'bukti_transfer' => null])->assertSessionHasErrors('referensi');
        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
    }

    public function test_transfer_manual_wajib_bukti(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['bukti_transfer' => null, 'referensi' => 'REF-1'])->assertSessionHasErrors('bukti_transfer');
        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
    }

    public function test_bukti_harus_gambar_yang_sah(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['bukti_transfer' => UploadedFile::fake()->create('bukti.pdf', 100, 'application/pdf')])
            ->assertSessionHasErrors('bukti_transfer');
        $this->kirim($pel, $p, ['bukti_transfer' => UploadedFile::fake()->create('bukti.png', 5000, 'image/png')])
            ->assertSessionHasErrors('bukti_transfer');   // di atas 4 MB

        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_kanal_jenis_dan_tanggal_divalidasi(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['kanal' => 'Tunai'])->assertSessionHasErrors('kanal');
        $this->kirim($pel, $p, ['jenis_pembayaran' => 'Cicilan'])->assertSessionHasErrors('jenis_pembayaran');
        $this->kirim($pel, $p, ['tanggal_bayar' => now('Asia/Jakarta')->addDays(2)->toDateString()])->assertSessionHasErrors('tanggal_bayar');
        $this->kirim($pel, $p, ['tanggal_bayar' => now('Asia/Jakarta')->subDays(5)->toDateString()])->assertSessionHasErrors('tanggal_bayar'); // sebelum pesanan dibuat
        $this->kirim($pel, $p, ['nominal' => 0])->assertSessionHasErrors('nominal');
        $this->kirim($pel, $p, ['nominal' => 'lima juta'])->assertSessionHasErrors('nominal');
        $this->kirim($pel, $p, ['referensi' => '<script>'])->assertSessionHasErrors('referensi');

        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
    }

    /* ---------- Skema DP / Lunas ---------- */

    public function test_nominal_melebihi_sisa_tagihan_ditolak(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['jenis_pembayaran' => 'Pelunasan', 'nominal' => 10_000_001])->assertSessionHasErrors('nominal');
        $this->kirim($pel, $p, ['nominal' => 10_000_001])->assertSessionHasErrors('nominal');
        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
    }

    public function test_dp_di_bawah_target_kebijakan_ditolak(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['nominal' => 4_999_999])->assertSessionHasErrors('nominal');
        $this->kirim($pel, $p, ['nominal' => 5_000_000])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('konfirmasi_pembayaran', 1);
    }

    public function test_pelunasan_harus_sama_dengan_sisa_tagihan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p, ['jenis_pembayaran' => 'Pelunasan', 'nominal' => 6_000_000])->assertSessionHasErrors('nominal');
        $this->kirim($pel, $p, ['jenis_pembayaran' => 'Pelunasan', 'nominal' => 10_000_000])->assertSessionHasNoErrors();   // lunas sekaligus
        $this->assertDatabaseCount('konfirmasi_pembayaran', 1);
    }

    public function test_dp_tidak_bisa_dikirim_lagi_setelah_dp_terpenuhi_dan_pelunasan_memakai_sisa(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $p->pembayaran()->create(['jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => 5_000_000, 'tanggal_bayar' => today()->toDateString()]);
        $p->refreshPembayaran();

        $this->kirim($pel, $p, ['jenis_pembayaran' => 'DP', 'nominal' => 1_000_000])->assertSessionHasErrors('jenis_pembayaran');
        $this->kirim($pel, $p, ['jenis_pembayaran' => 'Pelunasan', 'nominal' => 5_000_000])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('konfirmasi_pembayaran', 1);
    }

    public function test_pesanan_lunas_atau_dibatalkan_tidak_menerima_konfirmasi(): void
    {
        $pel = $this->pelanggan();

        $lunas = $this->pesanan($pel, ['status_pemesanan' => 'Selesai']);
        $lunas->pembayaran()->create(['jenis_pembayaran' => 'Pelunasan', 'metode_bayar' => 'Tunai', 'nominal' => 10_000_000, 'tanggal_bayar' => today()->toDateString()]);
        $lunas->refreshPembayaran();
        $this->kirim($pel, $lunas, ['jenis_pembayaran' => 'Pelunasan', 'nominal' => 1])->assertSessionHasErrors('konfirmasi');

        $batal = $this->pesanan($pel, ['status_pemesanan' => 'Dibatalkan']);
        $this->kirim($pel, $batal)->assertSessionHasErrors('konfirmasi');

        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
    }

    public function test_konfirmasi_ganda_yang_masih_menunggu_ditolak(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirim($pel, $p)->assertSessionHasNoErrors();
        $this->kirim($pel, $p)->assertSessionHasErrors('konfirmasi');

        $this->assertDatabaseCount('konfirmasi_pembayaran', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles());   // file kiriman kedua tidak tertinggal
    }

    /* ---------- Verifikasi admin ---------- */

    public function test_admin_menerima_dp_membuat_pembayaran_dan_mengonfirmasi_pesanan(): void
    {
        $admin = $this->admin();
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->kirim($pel, $p, ['referensi' => 'REF-9']);
        $k = KonfirmasiPembayaran::firstOrFail();

        $this->actingAs($admin, 'web')->post($this->terimaUrl($p, $k))->assertSessionHasNoErrors()->assertSessionHas('ok');

        $p->refresh();
        $this->assertSame('DP', $p->status_pembayaran);
        $this->assertSame('Dikonfirmasi', $p->status_pemesanan);   // DP 50% terpenuhi -> otomatis dikonfirmasi
        $this->assertSame(5_000_000, $p->terbayar());

        $bayar = Pembayaran::firstOrFail();
        $this->assertSame($p->id, (int) $bayar->pemesanan_id);
        $this->assertSame('DP', $bayar->jenis_pembayaran);
        $this->assertSame('Transfer', $bayar->metode_bayar);
        $this->assertSame(Pembayaran::KANAL_MANUAL, $bayar->kanal);
        $this->assertSame('REF-9', $bayar->referensi);
        $this->assertSame(5_000_000, (int) $bayar->nominal);
        $this->assertSame($admin->id, (int) $bayar->admin_id);
        $this->assertSame($k->bukti_transfer, $bayar->bukti_transaksi);

        $k->refresh();
        $this->assertSame(KonfirmasiPembayaran::DITERIMA, $k->status);
        $this->assertSame($bayar->id, (int) $k->pembayaran_id);
        $this->assertSame($admin->id, (int) $k->diverifikasi_oleh);
        $this->assertNotNull($k->diverifikasi_pada);

        // Jejak audit pembayaran ditulis.
        $riwayat = RiwayatPembayaran::firstOrFail();
        $this->assertSame(RiwayatPembayaran::DICATAT, $riwayat->aksi);
        $this->assertSame($bayar->id, (int) $riwayat->pembayaran_id);
        $this->assertSame($admin->id, (int) $riwayat->admin_id);
        $this->assertSame(Pembayaran::KANAL_MANUAL, $riwayat->data_baru['kanal']);
    }

    public function test_admin_menerima_pelunasan_membuat_status_lunas(): void
    {
        $admin = $this->admin();
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $p->pembayaran()->create(['jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => 5_000_000, 'tanggal_bayar' => today()->toDateString()]);
        $p->refreshPembayaran();
        $this->kirim($pel, $p, ['jenis_pembayaran' => 'Pelunasan', 'nominal' => 5_000_000, 'kanal' => Pembayaran::KANAL_VA, 'referensi' => 'VA-77', 'bukti_transfer' => null]);
        $k = KonfirmasiPembayaran::firstOrFail();

        $this->actingAs($admin, 'web')->post($this->terimaUrl($p, $k))->assertSessionHasNoErrors();

        $p->refresh();
        $this->assertSame('Lunas', $p->status_pembayaran);
        $this->assertSame(0, $p->sisa());
        $this->assertSame(Pembayaran::KANAL_VA, Pembayaran::latest('id')->first()->kanal);
    }

    public function test_konfirmasi_diterima_tidak_bisa_diproses_ulang_dan_tidak_membuat_pembayaran_ganda(): void
    {
        $admin = $this->admin();
        $p = $this->pesanan($this->pelanggan());
        $k = $this->konfirmasi($p, null);

        $this->actingAs($admin, 'web')->post($this->terimaUrl($p, $k))->assertSessionHasNoErrors();
        $this->actingAs($admin, 'web')->post($this->terimaUrl($p, $k))->assertSessionHasErrors('konfirmasi');
        $this->actingAs($admin, 'web')->post($this->tolakUrl($p, $k), ['alasan_tolak' => 'Salah'])->assertSessionHasErrors('konfirmasi');

        $this->assertDatabaseCount('pembayaran', 1);
        $this->assertSame(KonfirmasiPembayaran::DITERIMA, $k->fresh()->status);
        $this->assertSame(5_000_000, $p->fresh()->terbayar());
    }

    public function test_admin_tidak_bisa_menerima_bila_nominal_melebihi_sisa_saat_ini(): void
    {
        $admin = $this->admin();
        $p = $this->pesanan($this->pelanggan());
        $k = $this->konfirmasi($p, null, ['nominal' => 5_000_000]);

        // Admin lebih dulu mencatat pembayaran tunai sehingga sisa tagihan menyusut di bawah nominal konfirmasi.
        $p->pembayaran()->create(['jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => 7_000_000, 'tanggal_bayar' => today()->toDateString()]);
        $p->refreshPembayaran();

        $this->actingAs($admin, 'web')->post($this->terimaUrl($p, $k))->assertSessionHasErrors('konfirmasi');

        $this->assertSame(KonfirmasiPembayaran::MENUNGGU, $k->fresh()->status);
        $this->assertSame(7_000_000, $p->fresh()->terbayar());
        $this->assertDatabaseCount('pembayaran', 1);
    }

    public function test_admin_tidak_bisa_menerima_untuk_pesanan_dibatalkan(): void
    {
        $admin = $this->admin();
        $p = $this->pesanan($this->pelanggan(), ['status_pemesanan' => 'Dibatalkan']);
        $k = $this->konfirmasi($p, null);

        $this->actingAs($admin, 'web')->post($this->terimaUrl($p, $k))->assertSessionHasErrors('konfirmasi');

        $this->assertSame(KonfirmasiPembayaran::MENUNGGU, $k->fresh()->status);
        $this->assertDatabaseCount('pembayaran', 0);
    }

    public function test_admin_menolak_dengan_alasan_dan_tidak_ada_pembayaran_dibuat(): void
    {
        $admin = $this->admin();
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $k = $this->konfirmasi($p, $pel);

        // Alasan wajib.
        $this->actingAs($admin, 'web')->post($this->tolakUrl($p, $k), [])->assertSessionHasErrors('alasan_tolak');
        $this->assertSame(KonfirmasiPembayaran::MENUNGGU, $k->fresh()->status);

        $this->actingAs($admin, 'web')->post($this->tolakUrl($p, $k), ['alasan_tolak' => 'Nominal pada bukti tidak sesuai'])
            ->assertSessionHasNoErrors()->assertSessionHas('ok');

        $k->refresh();
        $this->assertSame(KonfirmasiPembayaran::DITOLAK, $k->status);
        $this->assertSame('Nominal pada bukti tidak sesuai', $k->alasan_tolak);
        $this->assertSame($admin->id, (int) $k->diverifikasi_oleh);
        $this->assertNotNull($k->diverifikasi_pada);
        $this->assertNull($k->pembayaran_id);

        $p->refresh();
        $this->assertSame(0, $p->terbayar());
        $this->assertSame('Belum Bayar', $p->status_pembayaran);
        $this->assertSame('Menunggu Konfirmasi', $p->status_pemesanan);
        $this->assertDatabaseCount('pembayaran', 0);

        // Setelah ditolak, pelanggan boleh mengirim konfirmasi baru.
        $this->kirim($pel, $p)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('konfirmasi_pembayaran', 2);
    }

    public function test_konfirmasi_harus_cocok_dengan_pesanan_di_url(): void
    {
        $admin = $this->admin();
        $pel = $this->pelanggan();
        $a = $this->pesanan($pel);
        $b = $this->pesanan($this->pelanggan());
        $k = $this->konfirmasi($a, $pel);

        $this->actingAs($admin, 'web')->post($this->terimaUrl($b, $k))->assertNotFound();
        $this->actingAs($admin, 'web')->post($this->tolakUrl($b, $k), ['alasan_tolak' => 'x'])->assertNotFound();

        $this->assertSame(KonfirmasiPembayaran::MENUNGGU, $k->fresh()->status);
        $this->assertDatabaseCount('pembayaran', 0);
    }

    public function test_admin_dapat_melihat_bukti_konfirmasi_dan_404_bila_tidak_ada(): void
    {
        $admin = $this->admin();
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->kirim($pel, $p);
        $k = KonfirmasiPembayaran::firstOrFail();

        $this->actingAs($admin, 'web')->get(route('admin.konfirmasi.bukti', $k))->assertOk();

        $tanpaBukti = $this->konfirmasi($p, $pel, ['status' => KonfirmasiPembayaran::DITOLAK]);
        $this->actingAs($admin, 'web')->get(route('admin.konfirmasi.bukti', $tanpaBukti))->assertNotFound();
    }

    public function test_halaman_admin_detail_pesanan_tetap_terbuka_dengan_konfirmasi(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->konfirmasi($p, $pel);

        $l = Layanan::create(['nama' => 'Wedding Lengkap', 'kategori' => 'Wedding', 'deskripsi' => 'Paket uji', 'harga' => 10_000_000]);
        $p->detail()->create(['layanan_id' => $l->id, 'jumlah' => 1, 'harga_satuan' => 10_000_000, 'subtotal' => 10_000_000]);

        $this->actingAs($this->admin(), 'web')->get(route('admin.pemesanan.show', $p))->assertOk()->assertSee($p->kode);
    }

    /* ---------- Konsistensi pembayaran admin ---------- */

    public function test_koreksi_pembayaran_menjadi_tunai_mengosongkan_kanal_dan_referensi(): void
    {
        $admin = $this->admin();
        $p = $this->pesanan($this->pelanggan());
        $k = $this->konfirmasi($p, null, ['referensi' => 'REF-5']);
        $this->actingAs($admin, 'web')->post($this->terimaUrl($p, $k))->assertSessionHasNoErrors();
        $bayar = Pembayaran::firstOrFail();
        $this->assertSame(Pembayaran::KANAL_MANUAL, $bayar->kanal);

        $this->actingAs($admin, 'web')->put(route('admin.pemesanan.pembayaran.update', [$p, $bayar]), [
            'jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => 5_000_000,
            'tanggal_bayar' => today()->toDateString(), 'alasan_pembayaran' => 'Ternyata dibayar tunai',
        ])->assertSessionHasNoErrors();

        $bayar->refresh();
        $this->assertSame('Tunai', $bayar->metode_bayar);
        $this->assertNull($bayar->kanal);
        $this->assertNull($bayar->referensi);
    }

    /* ---------- Notifikasi owner ---------- */

    public function test_owner_dinotifikasi_lewat_fonnte_bila_token_diisi(): void
    {
        config(['ikes.fonnte_token' => 'token-uji']);
        Http::fake();

        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->kirim($pel, $p)->assertSessionHasNoErrors();

        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.fonnte.com/send') && str_contains($r['message'], $p->kode));
        $this->assertDatabaseCount('konfirmasi_pembayaran', 1);
    }

    public function test_kegagalan_fonnte_tidak_menggagalkan_pengiriman_konfirmasi(): void
    {
        config(['ikes.fonnte_token' => 'token-uji']);
        Http::fake(fn () => throw new \RuntimeException('jaringan putus'));

        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->kirim($pel, $p)->assertRedirect(route('pemesanan.status', $p));
        $this->assertDatabaseCount('konfirmasi_pembayaran', 1);
    }

    /* ---------- Tahap 4A-1: akses, kepemilikan, dan konsistensi tambahan ---------- */

    public function test_admin_yang_login_tanpa_akun_pelanggan_diperlakukan_sebagai_tamu(): void
    {
        $p = $this->pesanan($this->pelanggan());

        // Guard admin ('web') dan guard pelanggan terpisah: login admin tidak membuka area pelanggan.
        $this->actingAs($this->admin(), 'web')->post($this->urlKirim($p), $this->payload())
            ->assertRedirect(route('pelanggan.login'));

        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_pesanan_yang_dihapus_lunak_tidak_bisa_dikonfirmasi(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $p->delete();   // soft delete

        $this->kirim($pel, $p)->assertForbidden();

        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_halaman_status_hanya_memuat_konfirmasi_milik_pesanan_sendiri(): void
    {
        $a = $this->pelanggan();
        $b = $this->pelanggan();
        $pesananA = $this->pesanan($a);
        $pesananB = $this->pesanan($b);
        $milikA = $this->konfirmasi($pesananA, $a);
        $this->konfirmasi($pesananB, $b);

        $res = $this->actingAs($a, 'pelanggan')->get(route('pemesanan.status', $pesananA))->assertOk();
        $this->assertSame([$milikA->id], $res->viewData('p')->konfirmasiPembayaran->pluck('id')->all());

        // Akun lain tidak bisa membuka halaman status pesanan A sama sekali.
        $this->actingAs($b, 'pelanggan')->get(route('pemesanan.status', $pesananA))->assertForbidden();
    }

    public function test_admin_tidak_bisa_menerima_dp_bila_dp_sudah_terpenuhi_pembayaran_lain(): void
    {
        $admin = $this->admin();
        $p = $this->pesanan($this->pelanggan());
        $k = $this->konfirmasi($p, null, ['jenis_pembayaran' => 'DP', 'nominal' => 4_000_000]);

        // Admin lebih dulu mencatat DP penuh (5 jt): sisa tagihan 5 jt, jadi nominal 4 jt masih muat, tetapi DP sudah terpenuhi.
        $p->pembayaran()->create(['jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => 5_000_000, 'tanggal_bayar' => today()->toDateString()]);
        $p->refreshPembayaran();

        $this->actingAs($admin, 'web')->post($this->terimaUrl($p, $k))->assertSessionHasErrors('konfirmasi');

        $this->assertSame(KonfirmasiPembayaran::MENUNGGU, $k->fresh()->status);
        $this->assertSame(5_000_000, $p->fresh()->terbayar());
        $this->assertDatabaseCount('pembayaran', 1);

        // Konfirmasi tersebut masih bisa ditolak admin.
        $this->actingAs($admin, 'web')->post($this->tolakUrl($p, $k), ['alasan_tolak' => 'DP sudah tercatat'])->assertSessionHasNoErrors();
        $this->assertSame(KonfirmasiPembayaran::DITOLAK, $k->fresh()->status);
    }

    public function test_admin_tidak_bisa_menerima_pelunasan_bila_nominal_tidak_sama_dengan_sisa(): void
    {
        $admin = $this->admin();
        $p = $this->pesanan($this->pelanggan());
        $p->pembayaran()->create(['jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => 5_000_000, 'tanggal_bayar' => today()->toDateString()]);
        $p->refreshPembayaran();
        // Sisa saat ini 5 jt, tetapi konfirmasi pelunasan hanya 3 jt.
        $k = $this->konfirmasi($p, null, ['jenis_pembayaran' => 'Pelunasan', 'nominal' => 3_000_000]);

        $this->actingAs($admin, 'web')->post($this->terimaUrl($p, $k))->assertSessionHasErrors('konfirmasi');

        $this->assertSame(KonfirmasiPembayaran::MENUNGGU, $k->fresh()->status);
        $this->assertSame('DP', $p->fresh()->status_pembayaran);
        $this->assertDatabaseCount('pembayaran', 1);
    }

    public function test_admin_mencatat_pembayaran_transfer_dengan_kanal_dan_tunai_tanpa_kanal(): void
    {
        $admin = $this->admin();
        $p = $this->pesanan($this->pelanggan());
        $url = route('admin.pemesanan.bayar', $p);

        $this->actingAs($admin, 'web')->post($url, [
            'jenis_pembayaran' => 'DP', 'metode_bayar' => 'Transfer', 'nominal' => 5_000_000,
            'tanggal_bayar' => today()->toDateString(), 'kanal' => Pembayaran::KANAL_VA, 'referensi' => 'VA-1234',
        ])->assertSessionHasNoErrors();

        $transfer = Pembayaran::firstOrFail();
        $this->assertSame(Pembayaran::KANAL_VA, $transfer->kanal);
        $this->assertSame('VA-1234', $transfer->referensi);
        $this->assertSame('Dikonfirmasi', $p->fresh()->status_pemesanan);
        // Jejak audit memuat kanal dan referensi.
        $riwayat = RiwayatPembayaran::where('pembayaran_id', $transfer->id)->firstOrFail();
        $this->assertSame(Pembayaran::KANAL_VA, $riwayat->data_baru['kanal']);
        $this->assertSame('VA-1234', $riwayat->data_baru['referensi']);

        // Tunai: kanal dan referensi yang ikut terkirim diabaikan.
        $this->actingAs($admin, 'web')->post($url, [
            'jenis_pembayaran' => 'Pelunasan', 'metode_bayar' => 'Tunai', 'nominal' => 5_000_000,
            'tanggal_bayar' => today()->toDateString(), 'kanal' => Pembayaran::KANAL_MANUAL, 'referensi' => 'ABC',
        ])->assertSessionHasNoErrors();

        $tunai = Pembayaran::latest('id')->firstOrFail();
        $this->assertSame('Tunai', $tunai->metode_bayar);
        $this->assertNull($tunai->kanal);
        $this->assertNull($tunai->referensi);
        $this->assertSame('Lunas', $p->fresh()->status_pembayaran);
    }

    public function test_admin_menolak_kanal_tidak_dikenal_dan_referensi_tidak_valid(): void
    {
        $admin = $this->admin();
        $p = $this->pesanan($this->pelanggan());
        $dasar = [
            'jenis_pembayaran' => 'DP', 'metode_bayar' => 'Transfer', 'nominal' => 5_000_000, 'tanggal_bayar' => today()->toDateString(),
        ];

        $this->actingAs($admin, 'web')->post(route('admin.pemesanan.bayar', $p), $dasar + ['kanal' => 'Kartu Kredit'])
            ->assertSessionHasErrors('kanal');
        $this->actingAs($admin, 'web')->post(route('admin.pemesanan.bayar', $p), $dasar + ['kanal' => Pembayaran::KANAL_VA, 'referensi' => '<script>'])
            ->assertSessionHasErrors('referensi');

        $this->assertDatabaseCount('pembayaran', 0);
    }

    public function test_pembayaran_admin_melebihi_sisa_ditolak_dan_tidak_meninggalkan_file(): void
    {
        $admin = $this->admin();
        $p = $this->pesanan($this->pelanggan());

        $this->actingAs($admin, 'web')->post(route('admin.pemesanan.bayar', $p), [
            'jenis_pembayaran' => 'Pelunasan', 'metode_bayar' => 'Transfer', 'nominal' => 10_000_001,
            'tanggal_bayar' => today()->toDateString(), 'bukti_transaksi' => $this->bukti(),
        ])->assertSessionHasErrors('nominal');

        $this->assertDatabaseCount('pembayaran', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_pembayaran_admin_ditolak_untuk_pesanan_dibatalkan_atau_lunas(): void
    {
        $admin = $this->admin();
        $batal = $this->pesanan($this->pelanggan(), ['status_pemesanan' => 'Dibatalkan']);
        $lunas = $this->pesanan($this->pelanggan());
        $lunas->pembayaran()->create(['jenis_pembayaran' => 'Pelunasan', 'metode_bayar' => 'Tunai', 'nominal' => 10_000_000, 'tanggal_bayar' => today()->toDateString()]);
        $lunas->refreshPembayaran();
        $isi = ['jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => 1_000_000, 'tanggal_bayar' => today()->toDateString()];

        $this->actingAs($admin, 'web')->post(route('admin.pemesanan.bayar', $batal), $isi)->assertSessionHasErrors('pembayaran');
        $this->actingAs($admin, 'web')->post(route('admin.pemesanan.bayar', $lunas), $isi)->assertSessionHasErrors('nominal');

        $this->assertDatabaseCount('pembayaran', 1);   // hanya pembayaran awal pesanan lunas
    }

    public function test_koreksi_pembayaran_mencatat_perubahan_kanal_di_riwayat(): void
    {
        $admin = $this->admin();
        $p = $this->pesanan($this->pelanggan());
        $k = $this->konfirmasi($p, null, ['referensi' => 'REF-5']);
        $this->actingAs($admin, 'web')->post($this->terimaUrl($p, $k))->assertSessionHasNoErrors();
        $bayar = Pembayaran::firstOrFail();

        $this->actingAs($admin, 'web')->put(route('admin.pemesanan.pembayaran.update', [$p, $bayar]), [
            'jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => 5_000_000,
            'tanggal_bayar' => today()->toDateString(), 'alasan_pembayaran' => 'Ternyata dibayar tunai',
        ])->assertSessionHasNoErrors();

        $riwayat = RiwayatPembayaran::where('aksi', RiwayatPembayaran::DIUBAH)->firstOrFail();
        $this->assertSame(Pembayaran::KANAL_MANUAL, $riwayat->data_lama['kanal']);
        $this->assertSame('REF-5', $riwayat->data_lama['referensi']);
        $this->assertNull($riwayat->data_baru['kanal']);
        $this->assertNull($riwayat->data_baru['referensi']);
    }
}
