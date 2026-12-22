<?php

namespace Tests\Feature;

use App\Models\{Admin, KonfirmasiPembayaran, Pembayaran, Pemesanan, TransaksiPembayaran};
use App\Services\Gateway\{FakeGateway, GatewayPembayaranInterface, HasilBuatVa, HasilPemrosesan};
use App\Services\{PelepasanKedaluwarsaService, PembayaranGatewayService, VirtualAccountDinamisService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Concerns\MenyiapkanDataPembayaran;
use Tests\TestCase;

/**
 * VirtualAccountDinamisService (buat/batalkan VA) dan keterkaitannya dengan Pemesanan: penolakan penerbitan, satu transaksi aktif per
 * pesanan, pembatalan otomatis lewat event model (total berubah / pesanan dibatalkan), serta scope soft-lock dan hard-lock.
 * Total biaya uji Rp 10.000.000 (DP 50% = Rp 5.000.000).
 */
class VirtualAccountDinamisServiceTest extends TestCase
{
    use RefreshDatabase;
    use MenyiapkanDataPembayaran;

    private VirtualAccountDinamisService $va;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanKonfigurasiGateway();
        config(['ikes.notifikasi.pengingat_soft_lock_jam' => 6]);
        $this->va = app(VirtualAccountDinamisService::class);
    }

    /** Pastikan $aksi ditolak dengan ValidationException (kunci 'va') yang pesannya memuat $potongPesan. */
    private function assertDitolak(callable $aksi, string $potongPesan): void
    {
        try {
            $aksi();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('va', $e->errors());
            $this->assertStringContainsString($potongPesan, $e->errors()['va'][0]);

            return;
        }

        $this->fail("ValidationException berisi '{$potongPesan}' diharapkan, tetapi tidak dilempar.");
    }

    private function jumlahMenunggu(Pemesanan $p): int
    {
        return TransaksiPembayaran::where('pemesanan_id', $p->id)->where('status', TransaksiPembayaran::MENUNGGU)->count();
    }

    /** Ganti gateway dengan FakeGateway yang gagal pada operasi tertentu. */
    private function gatewayRusak(bool $gagalTerbit, bool $gagalBatal): void
    {
        $this->app->bind(GatewayPembayaranInterface::class, fn () => new class($gagalTerbit, $gagalBatal) extends FakeGateway {
            public function __construct(private bool $gagalTerbit, private bool $gagalBatal) {}

            public function buatVa(TransaksiPembayaran $transaksi): HasilBuatVa
            {
                return $this->gagalTerbit ? throw new RuntimeException('gateway down') : parent::buatVa($transaksi);
            }

            public function batalkanVa(TransaksiPembayaran $transaksi): void
            {
                if ($this->gagalBatal) {
                    throw new RuntimeException('gateway down');
                }
            }
        });
    }

    /* ---------- Penerbitan ---------- */

    public function test_buat_dp_menerbitkan_va_untuk_kekurangan_dp_dengan_kedaluwarsa_mengikuti_soft_lock(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);

        $t = $this->va->buat($p, 'DP');

        $this->assertSame('DP', $t->jenis);
        $this->assertSame(5_000_000, $t->nominal);
        $this->assertSame('BCA', $t->bank);
        $this->assertSame('fake', $t->gateway);
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $t->status);
        $this->assertSame("{$p->kode}-DP-1", $t->order_id);
        $this->assertSame(15, strlen((string) $t->nomor_va));
        $this->assertSame('FAKE-' . $t->order_id, $t->id_transaksi_gateway);
        $this->assertTrue($t->kedaluwarsa_pada->equalTo($p->fresh()->soft_lock_sampai));

        // VA hanyalah tagihan: belum ada pembayaran, status pesanan tidak berubah.
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame('Belum Bayar', $p->fresh()->status_pembayaran);
    }

    public function test_buat_dp_memakai_kekurangan_dp_bila_sebagian_sudah_dibayar(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $this->catatTunai($p, 3_000_000);   // DP kebijakan Rp 5 jt

        $this->assertSame(2_000_000, $this->va->buat($p, 'DP')->nominal);
    }

    public function test_buat_pelunasan_menagih_sisa_dengan_kedaluwarsa_sepanjang_soft_lock(): void
    {
        $p = $this->buatPesanan();
        $this->catatTunai($p, 5_000_000);

        $t = $this->va->buat($p, 'Pelunasan');

        $this->assertSame('Pelunasan', $t->jenis);
        $this->assertSame(5_000_000, $t->nominal);
        $this->assertSame("{$p->kode}-LUNAS-1", $t->order_id);
        $this->assertTrue($t->kedaluwarsa_pada->between(now()->addHours(24)->subMinute(), now()->addHours(24)->addMinute()));
    }

    public function test_bank_dinormalkan_dan_masukan_tidak_valid_ditolak(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);

        $this->assertSame('BNI', $this->va->buat($p, 'DP', ' bni ')->bank);

        $this->assertDitolak(fn () => $this->va->buat($p, 'DP', 'X'), 'Bank untuk Virtual Account tidak valid');
        $this->assertDitolak(fn () => $this->va->buat($p, 'DP', 'BCA; DROP TABLE'), 'Bank untuk Virtual Account tidak valid');
        $this->assertDitolak(fn () => $this->va->buat($p, 'cicilan'), "Jenis tagihan harus 'DP' atau 'Pelunasan'");
        $this->assertSame(1, TransaksiPembayaran::count());
    }

    /* ---------- Penolakan ---------- */

    public function test_ditolak_bila_pesanan_menunggu_harga(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $this->menungguHarga($p);

        $this->assertDitolak(fn () => $this->va->buat($p, 'DP'), 'menunggu penetapan harga');
        $this->assertSame(0, TransaksiPembayaran::count());
    }

    public function test_ditolak_bila_pesanan_dibatalkan_atau_selesai(): void
    {
        $batal = $this->buatPesanan(['status_pemesanan' => 'Dibatalkan']);
        $selesai = $this->buatPesanan(['status_pemesanan' => 'Selesai']);

        $this->assertDitolak(fn () => $this->va->buat($batal, 'DP'), 'Dibatalkan tidak dapat menerima pembayaran');
        $this->assertDitolak(fn () => $this->va->buat($selesai, 'DP'), 'Selesai tidak dapat menerima pembayaran');
        $this->assertSame(0, TransaksiPembayaran::count());
    }

    public function test_ditolak_bila_tidak_ada_sisa_tagihan(): void
    {
        $lunas = $this->buatPesanan();
        $this->catatTunai($lunas, 10_000_000);
        $this->assertDitolak(fn () => $this->va->buat($lunas, 'Pelunasan'), 'sudah lunas');
        $this->assertDitolak(fn () => $this->va->buat($lunas, 'DP'), 'sudah lunas');

        $dpSudah = $this->buatPesanan();
        $this->catatTunai($dpSudah, 5_000_000);
        $this->assertDitolak(fn () => $this->va->buat($dpSudah, 'DP'), 'DP pesanan ini sudah terpenuhi');

        $this->assertSame(0, TransaksiPembayaran::count());
    }

    public function test_ditolak_bila_ada_konfirmasi_manual_yang_menunggu_verifikasi(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        KonfirmasiPembayaran::create([
            'pemesanan_id' => $p->id, 'pelanggan_id' => $p->pelanggan_id, 'jenis_pembayaran' => 'DP', 'kanal' => 'Transfer Manual',
            'nominal' => 5_000_000, 'tanggal_bayar' => today()->toDateString(),
        ]);

        $this->assertDitolak(fn () => $this->va->buat($p, 'DP'), 'menunggu verifikasi admin');
        $this->assertSame(0, TransaksiPembayaran::count());
    }

    public function test_ditolak_bila_batas_waktu_pembayaran_sudah_berakhir(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->subMinute()]);

        $this->assertDitolak(fn () => $this->va->buat($p, 'DP'), 'Batas waktu pembayaran sudah berakhir');
        $this->assertDitolak(fn () => $this->va->buat($p, 'Pelunasan'), 'Batas waktu pembayaran sudah berakhir');
        $this->assertSame(0, TransaksiPembayaran::count());
    }

    public function test_ditolak_dengan_pesan_jelas_bila_gateway_nonaktif(): void
    {
        config(['pembayaran.gateway.driver' => 'off']);
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);

        $this->assertDitolak(fn () => $this->va->buat($p, 'DP'), 'belum diaktifkan');
        $this->assertSame(0, TransaksiPembayaran::count());
    }

    /* ---------- Satu transaksi aktif per pesanan ---------- */

    public function test_permintaan_yang_sama_memakai_va_yang_ada_dan_permintaan_berbeda_menggantikannya(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);

        $a = $this->va->buat($p, 'DP');
        $this->assertSame($a->id, $this->va->buat($p, 'DP')->id);   // klik ganda: VA yang sama
        $this->assertSame(1, TransaksiPembayaran::count());

        // Bank lain = VA baru; yang lama dibatalkan.
        $b = $this->va->buat($p, 'DP', 'BNI');
        $this->assertNotSame($a->id, $b->id);
        $this->assertSame(TransaksiPembayaran::DIBATALKAN, $a->fresh()->status);
        $this->assertSame(1, $this->jumlahMenunggu($p));

        // Jenis lain (pelunasan penuh) juga menggantikan: tidak pernah ada dua VA aktif untuk satu pesanan.
        $c = $this->va->buat($p, 'Pelunasan');
        $this->assertSame(TransaksiPembayaran::DIBATALKAN, $b->fresh()->status);
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $c->fresh()->status);
        $this->assertSame(10_000_000, $c->nominal);
        $this->assertSame(1, $this->jumlahMenunggu($p));
        $this->assertSame($c->id, $this->va->aktifUntuk($p)->id);
    }

    public function test_va_lama_yang_kedaluwarsa_tidak_dipakai_ulang(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $lama = $this->va->buat($p, 'DP');
        $lama->update(['kedaluwarsa_pada' => now()->subMinute()]);

        $baru = $this->va->buat($p, 'DP');

        $this->assertNotSame($lama->id, $baru->id);
        $this->assertSame(TransaksiPembayaran::KEDALUWARSA, $lama->fresh()->status);
        $this->assertSame(1, $this->jumlahMenunggu($p));
    }

    public function test_gagal_menerbitkan_di_gateway_tidak_mengubah_apa_pun(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $a = $this->va->buat($p, 'DP');

        $this->gatewayRusak(gagalTerbit: true, gagalBatal: false);
        $this->assertDitolak(fn () => $this->va->buat($p, 'DP', 'BNI'), 'belum dapat diterbitkan');

        // Transaksi database dibatalkan: tidak ada baris yatim dan VA lama tetap berlaku.
        $this->assertSame(1, TransaksiPembayaran::count());
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $a->fresh()->status);
    }

    /* ---------- Pembatalan ---------- */

    public function test_batalkan_menutup_va_yang_menunggu_dan_aman_dipanggil_ulang(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $t = $this->va->buat($p, 'DP');

        $this->assertTrue($this->va->batalkan($t));
        $this->assertSame(TransaksiPembayaran::DIBATALKAN, $t->fresh()->status);
        $this->assertNull($this->va->aktifUntuk($p));
        $this->assertFalse($this->va->batalkan($t));   // sudah bukan Menunggu
    }

    public function test_va_yang_sudah_kedaluwarsa_ditandai_kedaluwarsa_saat_dibatalkan(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $t = $this->va->buat($p, 'DP');
        $t->update(['kedaluwarsa_pada' => now()->subMinute()]);

        $this->assertNull($this->va->aktifUntuk($p));
        $this->assertTrue($this->va->batalkan($t));
        $this->assertSame(TransaksiPembayaran::KEDALUWARSA, $t->fresh()->status);
    }

    public function test_va_yang_sudah_dibayar_tidak_dapat_dibatalkan(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $t = $this->va->buat($p, 'DP');
        $gateway = new FakeGateway();
        $n = $gateway->buatNotifikasiTertandatangani($t);
        $this->assertSame(HasilPemrosesan::DITERIMA, app(PembayaranGatewayService::class)->prosesWebhook($gateway, $n['body'], $n['header'])->kode);

        $this->assertFalse($this->va->batalkan($t));
        $this->assertSame(TransaksiPembayaran::DIBAYAR, $t->fresh()->status);
    }

    public function test_kegagalan_gateway_saat_membatalkan_tidak_menggagalkan_pembatalan_lokal(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $t = $this->va->buat($p, 'DP');

        $this->gatewayRusak(gagalTerbit: false, gagalBatal: true);

        $this->assertTrue($this->va->batalkan($t));
        $this->assertSame(TransaksiPembayaran::DIBATALKAN, $t->fresh()->status);
    }

    /* ---------- Pembatalan otomatis lewat event model ---------- */

    public function test_total_pesanan_berubah_membatalkan_va_aktif_dan_va_baru_memakai_nominal_baru(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $lama = $this->va->buat($p, 'DP');
        $this->assertSame(5_000_000, $lama->nominal);

        $p->update(['total_biaya' => 12_000_000]);

        $this->assertSame(TransaksiPembayaran::DIBATALKAN, $lama->fresh()->status);
        $this->assertSame(6_000_000, $this->va->buat($p->fresh(), 'DP')->nominal);
    }

    public function test_perubahan_lain_pada_pesanan_tidak_membatalkan_va(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $t = $this->va->buat($p, 'DP');

        $p->update(['lokasi_acara' => 'Gedung Lain']);
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $t->fresh()->status);

        // Pembayaran tunai yang tercatat menaikkan status pembayaran/pesanan, tetapi total tidak berubah: VA tidak disentuh.
        $this->catatTunai($p->fresh(), 1_000_000);
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $t->fresh()->status);
    }

    public function test_pesanan_dibatalkan_membatalkan_va_aktif(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $t = $this->va->buat($p, 'DP');

        $p->update(['status_pemesanan' => 'Dibatalkan']);

        $this->assertSame(TransaksiPembayaran::DIBATALKAN, $t->fresh()->status);
    }

    public function test_perubahan_total_menandai_va_yang_sudah_lewat_waktu_sebagai_kedaluwarsa(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $t = $this->va->buat($p, 'DP');
        $t->update(['kedaluwarsa_pada' => now()->subMinute()]);

        $p->update(['total_biaya' => 12_000_000]);

        $this->assertSame(TransaksiPembayaran::KEDALUWARSA, $t->fresh()->status);
    }

    public function test_pembatalan_otomatis_tetap_berjalan_secara_lokal_bila_gateway_nonaktif_atau_rusak(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $a = $this->va->buat($p, 'DP');

        config(['pembayaran.gateway.driver' => 'off']);   // gateway tidak dapat dibuat sama sekali
        $p->update(['total_biaya' => 12_000_000]);
        $this->assertSame(TransaksiPembayaran::DIBATALKAN, $a->fresh()->status);

        config(['pembayaran.gateway.driver' => 'fake']);
        $b = $this->va->buat($p->fresh(), 'DP');
        $this->gatewayRusak(gagalTerbit: false, gagalBatal: true);   // gateway membalas galat saat dibatalkan
        $p->update(['total_biaya' => 14_000_000]);
        $this->assertSame(TransaksiPembayaran::DIBATALKAN, $b->fresh()->status);
    }

    public function test_admin_mengubah_rincian_membatalkan_va_lama(): void
    {
        $this->actingAs(Admin::create(['nama' => 'Ike', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']), 'web');
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $baris = $this->tambahBarisLayanan($p);
        $lama = $this->va->buat($p, 'DP');

        $this->put(route('admin.pemesanan.rincian', $p), [
            'item' => [$baris->id => ['jumlah' => 1, 'harga_satuan' => 12_000_000]],
            'diskon' => 0, 'alasan_rincian' => 'Penyesuaian harga',
        ])->assertSessionHasNoErrors();

        $this->assertSame(12_000_000, (int) $p->fresh()->total_biaya);
        $this->assertSame(TransaksiPembayaran::DIBATALKAN, $lama->fresh()->status);
        $this->assertNull($this->va->aktifUntuk($p));
        $this->assertSame(6_000_000, $this->va->buat($p->fresh(), 'DP')->nominal);
    }

    /* ---------- Soft-lock dan hard-lock ---------- */

    public function test_va_aktif_melindungi_pesanan_dari_pelepasan_soft_lock(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->subMinutes(5)]);
        $t = $this->buatTagihan($p, ['kedaluwarsa_pada' => now()->addHour()]);   // diterbitkan sebelum tenggat, masih berlaku

        $this->assertSame(0, Pemesanan::kedaluwarsaSoftLock()->count());
        $this->assertSame(0, app(PelepasanKedaluwarsaService::class)->lepasSemua());
        $this->assertSame('Menunggu Konfirmasi', $p->fresh()->status_pemesanan);

        // Begitu VA ditutup, pelindungnya hilang dan pesanan dilepas seperti biasa.
        $this->va->batalkan($t);
        $this->assertSame(1, Pemesanan::kedaluwarsaSoftLock()->count());
        $this->assertSame(1, app(PelepasanKedaluwarsaService::class)->lepasSemua());
        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
    }

    public function test_va_kedaluwarsa_tidak_melindungi_dan_ditandai_kedaluwarsa_saat_pesanan_dilepas(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->subMinutes(5)]);
        $t = $this->buatTagihan($p, ['kedaluwarsa_pada' => now()->subMinute()]);

        $this->assertSame(1, Pemesanan::kedaluwarsaSoftLock()->count());
        $this->assertSame(1, app(PelepasanKedaluwarsaService::class)->lepasSemua());

        $this->assertSame('Dibatalkan', $p->fresh()->status_pemesanan);
        $this->assertSame(TransaksiPembayaran::KEDALUWARSA, $t->fresh()->status);
    }

    public function test_va_yang_dibatalkan_tidak_melindungi_pesanan(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->subMinutes(5)]);
        $this->buatTagihan($p, ['kedaluwarsa_pada' => now()->addHour(), 'status' => TransaksiPembayaran::DIBATALKAN]);

        $this->assertSame(1, Pemesanan::kedaluwarsaSoftLock()->count());
    }

    public function test_pesanan_dengan_va_aktif_bukan_lagi_soft_lock_melainkan_terkunci(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);

        // Tanpa VA: soft-lock biasa.
        $this->assertSame([$p->id], Pemesanan::sedangSoftLock()->pluck('id')->all());
        $this->assertSame([], Pemesanan::sudahTerkunci()->pluck('id')->all());
        $this->assertFalse($p->fresh()->terkunciKeras());
        $this->assertTrue($p->fresh()->dalamSoftLock());
        $this->assertSame(Pemesanan::KUNCI_SOFT, $p->fresh()->statusKunci()['kode']);

        // Dengan VA aktif: keluar dari sedangSoftLock, masuk sudahTerkunci, dan terkunciKeras().
        $t = $this->va->buat($p, 'DP');
        $this->assertSame([], Pemesanan::sedangSoftLock()->pluck('id')->all());
        $this->assertSame([$p->id], Pemesanan::sudahTerkunci()->pluck('id')->all());
        $segar = $p->fresh();
        $this->assertTrue($segar->terkunciKeras());
        $this->assertFalse($segar->dalamSoftLock());
        $kunci = $segar->statusKunci();
        $this->assertSame(Pemesanan::KUNCI_KERAS, $kunci['kode']);
        $this->assertStringContainsString('Virtual Account aktif', $kunci['keterangan']);

        // VA ditutup: kembali menjadi soft-lock.
        $this->va->batalkan($t);
        $this->assertSame([$p->id], Pemesanan::sedangSoftLock()->pluck('id')->all());
        $this->assertSame([], Pemesanan::sudahTerkunci()->pluck('id')->all());
        $this->assertFalse($p->fresh()->terkunciKeras());
    }

    public function test_penanda_ada_va_aktif_dari_daftar_admin_dibaca_tanpa_query_tambahan(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $this->va->buat($p, 'DP');

        $baris = Pemesanan::withExists([
            'pembayaran as ada_pembayaran',
            'konfirmasiPembayaran as ada_bukti_aktif' => fn ($w) => $w->where('status', '!=', KonfirmasiPembayaran::DITOLAK),
            'transaksiPembayaran as ada_va_aktif' => fn ($w) => $w->aktif(),
        ])->findOrFail($p->id);

        DB::enableQueryLog();
        $this->assertTrue($baris->terkunciKeras());
        $this->assertCount(0, DB::getQueryLog());
    }

    public function test_daftar_pesanan_admin_tampil_dengan_penanda_va_aktif(): void
    {
        $this->actingAs(Admin::create(['nama' => 'Ike', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']), 'web');
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $this->va->buat($p, 'DP');

        $this->get(route('admin.pemesanan.index'))->assertOk()->assertSee($p->kode);
    }

    /* ---------- Dari penerbitan sampai pembayaran ---------- */

    public function test_dari_buat_va_sampai_dp_dan_pelunasan_lewat_webhook(): void
    {
        $p = $this->buatPesanan(['soft_lock_sampai' => now()->addHours(20)]);
        $gateway = new FakeGateway();
        $layanan = app(PembayaranGatewayService::class);

        $dp = $this->va->buat($p, 'DP');
        $n = $gateway->buatNotifikasiTertandatangani($dp);
        $this->assertSame(HasilPemrosesan::DITERIMA, $layanan->prosesWebhook($gateway, $n['body'], $n['header'])->kode);

        $p->refresh();
        $this->assertSame('Dikonfirmasi', $p->status_pemesanan);
        $this->assertSame('DP', $p->status_pembayaran);
        $this->assertSame(TransaksiPembayaran::DIBAYAR, $dp->fresh()->status);

        // DP sudah terpenuhi: tidak ada tagihan DP baru.
        $this->assertDitolak(fn () => $this->va->buat($p->fresh(), 'DP'), 'DP pesanan ini sudah terpenuhi');

        $lunas = $this->va->buat($p->fresh(), 'Pelunasan');
        $this->assertSame(5_000_000, $lunas->nominal);
        $n = $gateway->buatNotifikasiTertandatangani($lunas);
        $this->assertSame(HasilPemrosesan::DITERIMA, $layanan->prosesWebhook($gateway, $n['body'], $n['header'])->kode);
        $this->assertSame('Lunas', $p->fresh()->status_pembayaran);
        $this->assertSame(2, Pembayaran::count());
    }
}
