<?php

namespace Tests\Feature;

use App\Models\{Admin, Klien, KonfirmasiPembayaran, Layanan, Pelanggan, Pemesanan, Testimoni};
use App\Services\{AturanPemesananService, WhatsAppService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Aturan inti pemesanan: jendela tanggal H-30..H-90 (WIB), kuota 3 per tanggal, maksimal 2 layanan,
 * custom request per layanan, 1 akun = 1 pemesanan aktif, validasi nomor WhatsApp, relasi user pada testimoni.
 *
 * Pemesanan wajib login pelanggan. Tiap kiriman memakai akun baru kecuali test sengaja memakai akun yang sama,
 * supaya batas 1 akun = 1 pemesanan aktif tidak mengganggu test yang menguji aturan lain.
 */
class AturanPemesananTest extends TestCase
{
    use RefreshDatabase;

    private int $urut = 0;
    private int $akun = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false]);
    }

    /** Tanggal 'Y-m-d' n hari dari hari ini menurut WIB. */
    private function hari(int $n): string
    {
        return now('Asia/Jakarta')->startOfDay()->addDays($n)->toDateString();
    }

    private function layanan(string $nama = 'Wedding Lengkap', string $kategori = 'Wedding', int $harga = 35_000_000): Layanan
    {
        return Layanan::create(['nama' => $nama, 'kategori' => $kategori, 'deskripsi' => 'Paket uji', 'harga' => $harga]);
    }

    /** Satu baris layanan untuk payload. */
    private function baris(Layanan $l, int $jumlah = 1, ?string $request = null): array
    {
        return ['layanan_id' => $l->id, 'jumlah' => $jumlah] + ($request !== null ? ['custom_request' => $request] : []);
    }

    /** Payload pemesanan; nomor WA selalu berbeda (valid) agar tiap pemesanan klien baru. */
    private function data(array $items, array $o = []): array
    {
        $this->urut++;

        return array_merge([
            'nama' => 'Ayu Pratiwi',
            'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT),
            'items' => $items,
            'tanggal_acara' => $this->hari(45),
            'lokasi_acara' => 'Gedung Uji',
        ], $o);
    }

    private function pelanggan(?string $email = null): Pelanggan
    {
        $this->akun++;

        return Pelanggan::create([
            'nama' => 'Rina ' . $this->akun, 'email' => $email ?? "rina{$this->akun}@ikes.test",
            'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ]);
    }

    /** Kirim form pemesanan sebagai pelanggan (akun baru bila $pel kosong). */
    private function kirim(array $data, ?Pelanggan $pel = null)
    {
        return $this->actingAs($pel ?? $this->pelanggan(), 'pelanggan')->post('/pemesanan', $data);
    }

    /* ---------- Jendela tanggal H-30..H-90 ---------- */

    public function test_tanggal_di_luar_h30_sampai_h90_ditolak(): void
    {
        $items = [$this->baris($this->layanan())];

        foreach ([-5, 0, 29, 91] as $n) {
            $this->kirim($this->data($items, ['tanggal_acara' => $this->hari($n)]))
                ->assertSessionHasErrors('tanggal_acara');
        }
        $this->assertDatabaseCount('pemesanan', 0);
    }

    public function test_batas_h30_dan_h90_masih_diterima(): void
    {
        $items = [$this->baris($this->layanan())];

        foreach ([30, 90] as $n) {
            $this->kirim($this->data($items, ['tanggal_acara' => $this->hari($n)]))
                ->assertSessionHasNoErrors();
        }
        $this->assertDatabaseCount('pemesanan', 2);
    }

    public function test_jendela_dihitung_dalam_wib(): void
    {
        $aturan = app(AturanPemesananService::class);
        [$awal, $akhir] = $aturan->jendela();

        $this->assertSame('Asia/Jakarta', $awal->getTimezone()->getName());
        $this->assertSame($this->hari(30), $awal->toDateString());
        $this->assertSame($this->hari(90), $akhir->toDateString());
        $this->assertNull($aturan->pesanJikaDiLuarJendela($this->hari(30)));
        $this->assertNotNull($aturan->pesanJikaDiLuarJendela($this->hari(29)));
        $this->assertNotNull($aturan->pesanJikaDiLuarJendela($this->hari(91)));
    }

    /* ---------- Kuota 3 per tanggal ---------- */

    public function test_maksimal_tiga_pemesanan_per_tanggal(): void
    {
        $items = [$this->baris($this->layanan())];

        foreach (range(1, 3) as $_) {
            $this->kirim($this->data($items))->assertSessionHasNoErrors();
        }
        $this->kirim($this->data($items))->assertSessionHasErrors('tanggal_acara');
        $this->assertDatabaseCount('pemesanan', 3);

        // Tanggal lain tidak terpengaruh.
        $this->kirim($this->data($items, ['tanggal_acara' => $this->hari(46)]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('pemesanan', 4);
    }

    public function test_pesanan_dibatalkan_membebaskan_kuota(): void
    {
        $items = [$this->baris($this->layanan())];
        foreach (range(1, 3) as $_) {
            $this->kirim($this->data($items));
        }
        $this->kirim($this->data($items))->assertSessionHasErrors('tanggal_acara');

        Pemesanan::firstOrFail()->update(['status_pemesanan' => 'Dibatalkan']);

        $this->kirim($this->data($items))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('pemesanan', 4);
    }

    public function test_tanggal_penuh_dalam_jendela_terdaftar(): void
    {
        $items = [$this->baris($this->layanan())];
        foreach (range(1, 3) as $_) {
            $this->kirim($this->data($items));
        }
        $this->kirim($this->data($items, ['tanggal_acara' => $this->hari(46)]));

        $aturan = app(AturanPemesananService::class);
        $this->assertSame([$this->hari(45)], $aturan->tanggalPenuhDalamJendela());
        $this->assertSame(0, $aturan->kuotaTersisa($this->hari(45)));
        $this->assertSame(2, $aturan->kuotaTersisa($this->hari(46)));
    }

    public function test_admin_tidak_bisa_reschedule_ke_tanggal_yang_penuh(): void
    {
        $items = [$this->baris($this->layanan())];
        foreach (range(1, 3) as $_) {
            $this->kirim($this->data($items, ['tanggal_acara' => $this->hari(60)]));
        }
        $this->kirim($this->data($items, ['tanggal_acara' => $this->hari(45)]));
        $p = Pemesanan::whereDate('tanggal_acara', $this->hari(45))->firstOrFail();

        $admin = Admin::create(['nama' => 'Admin Uji', 'email' => 'uji@ikes.test', 'password' => 'rahasia123']);

        // Guard 'web' disebut eksplisit: actingAs() pelanggan di atas memindahkan guard default ke 'pelanggan'.
        $this->actingAs($admin, 'web')
            ->post(route('admin.pemesanan.reschedule', $p), ['tanggal_baru' => $this->hari(60), 'alasan' => 'Ganti jadwal'])
            ->assertSessionHasErrors('tanggal_baru');
        $this->assertSame($this->hari(45), $p->fresh()->tanggal_acara->toDateString());
        $this->assertDatabaseCount('riwayat_reschedule', 0);

        $this->actingAs($admin, 'web')
            ->post(route('admin.pemesanan.reschedule', $p), ['tanggal_baru' => $this->hari(61), 'alasan' => 'Ganti jadwal'])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->hari(61), $p->fresh()->tanggal_acara->toDateString());
    }

    /* ---------- Maksimal 2 layanan ---------- */

    public function test_maksimal_dua_layanan_berbeda_per_pemesanan(): void
    {
        $a = $this->layanan('Paket A');
        $b = $this->layanan('Paket B', 'Catering', 50_000);
        $c = $this->layanan('Paket C', 'Catering', 60_000);

        $this->kirim($this->data([$this->baris($a), $this->baris($b, 50), $this->baris($c, 50)]))
            ->assertSessionHasErrors('items');
        $this->assertDatabaseCount('pemesanan', 0);

        $this->kirim($this->data([$this->baris($a), $this->baris($b, 50)]))->assertSessionHasNoErrors();
        // Baris yang layanannya sama digabung dan dihitung satu layanan.
        $this->kirim($this->data([$this->baris($b, 10), $this->baris($b, 20)]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('pemesanan', 2);
    }

    /* ---------- Custom request per layanan, tanpa catatan umum ---------- */

    public function test_custom_request_tersimpan_per_layanan_dan_digabung_untuk_layanan_sama(): void
    {
        $a = $this->layanan('Paket A');
        $b = $this->layanan('Paket B', 'Catering', 50_000);

        $this->kirim($this->data([
            $this->baris($a, 1, 'Warna dekor emas'),
            $this->baris($b, 50, 'Tanpa pedas'),
            $this->baris($b, 50, 'Tanpa kacang'),
        ]))->assertSessionHasNoErrors();

        $p = Pemesanan::with('detail')->firstOrFail();
        $da = $p->detail->firstWhere('layanan_id', $a->id);
        $db = $p->detail->firstWhere('layanan_id', $b->id);
        $this->assertSame('Warna dekor emas', $da->custom_request);
        $this->assertSame("Tanpa pedas\nTanpa kacang", $db->custom_request);
        $this->assertSame(100, (int) $db->jumlah);

        // Pesan WhatsApp memuat custom request di bawah layanannya masing-masing.
        $wa = urldecode($p->waUrl());
        $this->assertStringContainsString('Warna dekor emas', $wa);
        $this->assertStringContainsString('Tanpa pedas', $wa);
    }

    public function test_custom_request_tanpa_isi_disimpan_null(): void
    {
        $this->kirim($this->data([$this->baris($this->layanan(), 1, '   ')]));

        $this->assertNull(Pemesanan::with('detail')->firstOrFail()->detail->first()->custom_request);
    }

    public function test_catatan_umum_tidak_lagi_disimpan(): void
    {
        $this->kirim($this->data([$this->baris($this->layanan())], ['catatan' => 'Catatan umum lama']))
            ->assertSessionHasNoErrors();

        $this->assertNull(Pemesanan::firstOrFail()->catatan);
    }

    /* ---------- 1 akun = 1 pemesanan aktif ---------- */

    public function test_satu_akun_hanya_boleh_satu_pemesanan_aktif(): void
    {
        $items = [$this->baris($this->layanan())];
        $pel = $this->pelanggan();

        $this->kirim($this->data($items), $pel)->assertSessionHasNoErrors();
        $this->assertEquals($pel->id, Pemesanan::firstOrFail()->pelanggan_id);

        $this->kirim($this->data($items, ['tanggal_acara' => $this->hari(50)]), $pel)
            ->assertSessionHasErrors('pemesanan');
        $this->assertDatabaseCount('pemesanan', 1);

        // Akun lain tidak terpengaruh.
        $this->kirim($this->data($items, ['tanggal_acara' => $this->hari(50)]), $this->pelanggan())
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('pemesanan', 2);
    }

    public function test_akun_boleh_memesan_lagi_setelah_pesanan_selesai_atau_dibatalkan(): void
    {
        $items = [$this->baris($this->layanan())];
        $pel = $this->pelanggan();

        $this->kirim($this->data($items), $pel);
        Pemesanan::firstOrFail()->update(['status_pemesanan' => 'Dibatalkan']);

        $this->kirim($this->data($items, ['tanggal_acara' => $this->hari(50)]), $pel)
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('pemesanan', 2);

        Pemesanan::orderByDesc('id')->firstOrFail()->update(['status_pemesanan' => 'Selesai']);
        $this->kirim($this->data($items, ['tanggal_acara' => $this->hari(55)]), $pel)
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('pemesanan', 3);
    }

    /* ---------- Nomor WhatsApp ---------- */

    public function test_normalisasi_dan_format_nomor_whatsapp(): void
    {
        $wa = app(WhatsAppService::class);

        foreach (['0812-3456-7890', '+62 812 3456 7890', '6281234567890', '81234567890', '0062 812 3456 7890', '+62 (0)812-3456-7890'] as $n) {
            $this->assertTrue($wa->formatValid($n), "seharusnya valid: $n");
            $this->assertSame('6281234567890', $wa->normalisasi($n), "normalisasi: $n");
        }
        foreach (['', '123', '08123', '0212345678', 'abcdefghij', '0812345678901234567'] as $n) {
            $this->assertFalse($wa->formatValid($n), "seharusnya tidak valid: $n");
        }
    }

    public function test_cek_aktif_nomor_terdaftar(): void
    {
        config(['ikes.fonnte_token' => 'token-uji']);
        Http::fake(['api.fonnte.com/validate' => Http::response(['status' => true, 'registered' => ['6281234567890'], 'not_registered' => []])]);

        $this->assertTrue(app(WhatsAppService::class)->cekAktif('0812-3456-7890'));
    }

    public function test_cek_aktif_nomor_tidak_terdaftar(): void
    {
        config(['ikes.fonnte_token' => 'token-uji']);
        Http::fake(['api.fonnte.com/validate' => Http::response(['status' => true, 'registered' => [], 'not_registered' => ['6281234567890']])]);

        $this->assertFalse(app(WhatsAppService::class)->cekAktif('0812-3456-7890'));
    }

    public function test_cek_aktif_tidak_diketahui_bila_gateway_nonaktif(): void
    {
        // Tanpa token: tidak memanggil gateway sama sekali.
        Http::fake();

        $this->assertNull(app(WhatsAppService::class)->cekAktif('0812-3456-7890'));
        Http::assertNothingSent();
    }

    public function test_cek_aktif_tidak_diketahui_bila_device_fonnte_terputus(): void
    {
        config(['ikes.fonnte_token' => 'token-uji']);
        Http::fake(['api.fonnte.com/validate' => Http::response(['status' => false, 'reason' => 'device disconnected'])]);

        $this->assertNull(app(WhatsAppService::class)->cekAktif('0812-3456-7890'));
        Http::assertSentCount(1);
    }

    public function test_pemesanan_menolak_nomor_yang_dipastikan_tidak_terdaftar_bila_cek_aktif_menyala(): void
    {
        config(['ikes.fonnte_token' => 'token-uji', 'ikes.wa.cek_aktif' => true]);
        Http::fake(fn ($r) => str_contains($r->url(), '/validate')
            ? Http::response(['status' => true, 'registered' => [], 'not_registered' => ['6281234560001']])
            : Http::response([], 200));

        $this->kirim($this->data([$this->baris($this->layanan())]))->assertSessionHasErrors('no_hp');
        $this->assertDatabaseCount('pemesanan', 0);
    }

    public function test_pemesanan_tetap_diterima_bila_gateway_tidak_bisa_dihubungi(): void
    {
        config(['ikes.fonnte_token' => 'token-uji', 'ikes.wa.cek_aktif' => true]);
        Http::fake(fn ($r) => str_contains($r->url(), '/validate')
            ? Http::response(['status' => false, 'reason' => 'device disconnected'])
            : Http::response([], 200));

        $this->kirim($this->data([$this->baris($this->layanan())]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('pemesanan', 1);
    }

    /* ---------- Testimoni berelasi user, kanal pembayaran ---------- */

    public function test_testimoni_menyimpan_akun_penulis_dan_menolak_akun_lain(): void
    {
        $pel = $this->pelanggan();
        $lain = $this->pelanggan('lain@ikes.test');
        $this->kirim($this->data([$this->baris($this->layanan())]), $pel);
        $p = Pemesanan::firstOrFail();
        $isi = ['kode' => $p->kode, 'rating' => 5, 'isi' => 'Pelayanan sangat memuaskan, terima kasih.'];

        // Akun yang bukan pemilik pesanan ditolak.
        $this->actingAs($lain, 'pelanggan')->post('/testimoni', $isi)->assertSessionHasErrors('kode');
        $this->assertDatabaseCount('testimoni', 0);

        // Pemilik pun belum boleh selama pesanan belum Selesai (aturan: KelayakanTestimoniService).
        $this->actingAs($pel, 'pelanggan')->post('/testimoni', $isi)->assertSessionHasErrors('kode');
        $this->assertDatabaseCount('testimoni', 0);

        $p->update(['status_pemesanan' => 'Selesai']);
        $this->actingAs($pel, 'pelanggan')->post('/testimoni', $isi)->assertSessionHasNoErrors();
        $t = Testimoni::firstOrFail();
        $this->assertEquals($pel->id, $t->pelanggan_id);
        $this->assertTrue($t->pelanggan->is($pel));
        $this->assertSame(1, $pel->testimoni()->count());
    }

    public function test_pesanan_lama_tanpa_akun_tidak_bisa_diberi_testimoni_baru(): void
    {
        // Pesanan dari sebelum wajib login: pelanggan_id NULL. Tidak dimiliki siapa pun, jadi tidak layak diberi testimoni
        // baru (walau berstatus Selesai). Testimoni lama yang sudah ada tetap utuh (lihat KelayakanTestimoniTest).
        $k = Klien::create(['nama' => 'Klien Lama', 'no_hp' => '0813-0000-1111']);
        $p = Pemesanan::create([
            'kode' => 'IKG-2026-901', 'klien_id' => $k->id, 'tanggal_acara' => $this->hari(45),
            'lokasi_acara' => 'Gedung Lama', 'total_biaya' => 1000, 'status_pemesanan' => 'Selesai',
        ]);
        $this->assertNull($p->fresh()->pelanggan_id);

        $this->actingAs($this->pelanggan(), 'pelanggan')
            ->post('/testimoni', ['kode' => $p->kode, 'rating' => 4, 'isi' => 'Dekorasinya bagus sekali, rapi.'])
            ->assertSessionHasErrors(['kode' => \App\Services\KelayakanTestimoniService::PESAN_TIDAK_DITEMUKAN]);
        $this->assertDatabaseCount('testimoni', 0);
    }

    public function test_konfirmasi_pembayaran_menunggu_tidak_dihitung_sebagai_pembayaran(): void
    {
        $this->kirim($this->data([$this->baris($this->layanan())], ['metode_bayar_pilihan' => 'Virtual Account']));
        $p = Pemesanan::firstOrFail();
        $this->assertSame('Virtual Account', $p->metode_bayar_pilihan);

        $k = KonfirmasiPembayaran::create([
            'pemesanan_id' => $p->id, 'jenis_pembayaran' => 'DP', 'kanal' => 'Transfer Manual',
            'nominal' => 17_500_000, 'tanggal_bayar' => today()->toDateString(), 'bukti_transfer' => 'bukti-pembayaran/uji.jpg',
        ]);

        $this->assertSame(KonfirmasiPembayaran::MENUNGGU, $k->fresh()->status);
        $this->assertSame(1, $p->konfirmasiPembayaran()->count());
        // Belum diverifikasi: tidak masuk pembayaran, status tetap Belum Bayar.
        $this->assertSame(0, $p->terbayar());
        $this->assertSame('Belum Bayar', $p->fresh()->status_pembayaran);
    }

    public function test_kanal_pembayaran_tidak_dikenal_ditolak(): void
    {
        $this->kirim($this->data([$this->baris($this->layanan())], ['metode_bayar_pilihan' => 'Kartu Kredit']))
            ->assertSessionHasErrors('metode_bayar_pilihan');
        $this->assertDatabaseCount('pemesanan', 0);
    }
}
