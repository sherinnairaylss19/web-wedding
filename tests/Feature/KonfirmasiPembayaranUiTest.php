<?php

namespace Tests\Feature;

use App\Models\{Admin, Klien, KonfirmasiPembayaran, Pelanggan, Pembayaran, Pemesanan};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Tahap 4A-2: tampilan konfirmasi pembayaran.
 *  - Pelanggan (client/status.blade.php): form kirim konfirmasi, riwayat + status + alasan penolakan, old() dan galat validasi.
 *  - Admin (admin/pemesanan/show.blade.php): daftar konfirmasi, tombol terima/tolak, dan galat kunci 'konfirmasi' / 'alasan_tolak'.
 * Aturan bisnis dan otorisasi diuji di KonfirmasiPembayaranTest; di sini yang diperiksa adalah apa yang dirender.
 * Total biaya uji Rp 10.000.000, DP 50% = Rp 5.000.000.
 */
class KonfirmasiPembayaranUiTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ikes.fonnte_token' => null, 'ikes.dp_persen' => 50,
            'ikes.rekening' => ['bank' => 'BCA', 'nomor' => '1234567890', 'atas_nama' => 'Ike Gallery'],
        ]);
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

    private function pesanan(Pelanggan $pel, array $o = []): Pemesanan
    {
        $this->urut++;
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urut, 4, '0', STR_PAD_LEFT)]);

        return Pemesanan::create(array_merge([
            'kode' => sprintf('IKG-2026-%03d', $this->urut), 'klien_id' => $k->id, 'pelanggan_id' => $pel->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji',
            'total_biaya' => 10_000_000, 'status_pemesanan' => 'Menunggu Konfirmasi',
        ], $o));
    }

    /** Catat pembayaran langsung (seolah sudah dicatat admin) dan hitung ulang status. */
    private function bayar(Pemesanan $p, int $nominal): void
    {
        $p->pembayaran()->create(['jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => $nominal, 'tanggal_bayar' => today()->toDateString()]);
        $p->refreshPembayaran();
    }

    private function konfirmasi(Pemesanan $p, Pelanggan $pel, array $o = []): KonfirmasiPembayaran
    {
        return KonfirmasiPembayaran::create(array_merge([
            'pemesanan_id' => $p->id, 'pelanggan_id' => $pel->id, 'jenis_pembayaran' => 'DP',
            'kanal' => Pembayaran::KANAL_MANUAL, 'nominal' => 5_000_000, 'tanggal_bayar' => today()->toDateString(),
            'status' => KonfirmasiPembayaran::MENUNGGU,
        ], $o));
    }

    private function bukti(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('bukti.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        ));
    }

    private function payload(array $o = []): array
    {
        return array_merge([
            'jenis_pembayaran' => 'DP', 'kanal' => Pembayaran::KANAL_MANUAL, 'nominal' => 5_000_000,
            'tanggal_bayar' => now('Asia/Jakarta')->toDateString(), 'bukti_transfer' => $this->bukti(),
        ], $o);
    }

    private function halamanStatus(Pelanggan $pel, Pemesanan $p)
    {
        return $this->actingAs($pel, 'pelanggan')->get(route('pemesanan.status', $p));
    }

    /* =====================================================================
     *  PELANGGAN: halaman status
     * ===================================================================== */

    public function test_status_menampilkan_form_konfirmasi_untuk_pemilik(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Konfirmasi Pembayaran')
            ->assertSee('action="' . route('pemesanan.konfirmasi.store', $p) . '"', false)
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('name="_token"', false)
            ->assertSee('name="jenis_pembayaran"', false)
            ->assertSee('name="kanal"', false)
            ->assertSee('name="nominal"', false)
            ->assertSee('name="tanggal_bayar"', false)
            ->assertSee('name="referensi"', false)
            ->assertSee('name="bukti_transfer"', false)
            ->assertSee('name="catatan"', false)
            ->assertSee('Virtual Account')->assertSee('Transfer Manual')
            ->assertSee('<option value="DP"', false)
            // Nominal awal = kekurangan DP; hint menyebut aturan DP dan pelunasan.
            ->assertSee('value="5000000"', false)
            ->assertSee('DP minimal ' . rupiah(5_000_000))
            ->assertSee('Pelunasan harus sama dengan sisa tagihan ' . rupiah(10_000_000))
            // Rekening transfer manual dari konfigurasi.
            ->assertSee('1234567890')->assertSee('Ike Gallery')
            ->assertDontSee('Riwayat Konfirmasi')->assertDontSee('Menunggu verifikasi admin');
    }

    public function test_setelah_dp_terpenuhi_form_hanya_menawarkan_pelunasan_sebesar_sisa(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->bayar($p, 5_000_000);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('<option value="Pelunasan"', false)
            ->assertDontSee('<option value="DP"', false)
            ->assertSee('value="5000000"', false)           // sisa tagihan
            ->assertDontSee('DP minimal');
    }

    public function test_konfirmasi_menunggu_menampilkan_pemberitahuan_dan_menyembunyikan_form(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->konfirmasi($p, $pel, ['referensi' => 'REF-77', 'catatan' => 'Atas nama Ayu', 'bukti_transfer' => 'bukti-konfirmasi/a.png']);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Menunggu verifikasi admin')
            ->assertSee('Riwayat Konfirmasi')
            ->assertSee('Menunggu')                          // badge status
            ->assertSee('DP · ' . rupiah(5_000_000))
            ->assertSee('Transfer Manual')
            ->assertSee('REF-77')->assertSee('Atas nama Ayu')->assertSee('terlampir')
            ->assertDontSee('id="formKonfirmasi"', false)
            ->assertDontSee('Kirim Konfirmasi Pembayaran');
    }

    public function test_konfirmasi_ditolak_menampilkan_alasan_ter_escape_dan_membuka_form_kembali(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $alasan = '<script>alert("x")</script> Nominal tidak sesuai';
        $this->konfirmasi($p, $pel, [
            'status' => KonfirmasiPembayaran::DITOLAK, 'alasan_tolak' => $alasan, 'diverifikasi_pada' => now(),
            'referensi' => '<b>REF</b>', 'catatan' => '<i>cat</i>',
        ]);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Ditolak')
            ->assertSee('Alasan penolakan')
            ->assertSee('Konfirmasi terakhir Anda ditolak')
            // Isi dari pengguna/admin selalu ter-escape.
            ->assertSee(e($alasan), false)
            ->assertDontSee('<script>alert("x")</script>', false)
            ->assertSee(e('<b>REF</b>'), false)->assertDontSee('<b>REF</b>', false)
            ->assertSee(e('<i>cat</i>'), false)->assertDontSee('<i>cat</i>', false)
            // Pelanggan boleh mengirim ulang.
            ->assertSee('id="formKonfirmasi"', false)
            ->assertSee('Kirim Konfirmasi Pembayaran');
    }

    public function test_konfirmasi_diterima_ditampilkan_sebagai_diverifikasi(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->bayar($p, 5_000_000);
        $this->konfirmasi($p, $pel, ['status' => KonfirmasiPembayaran::DITERIMA, 'diverifikasi_pada' => now()]);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Diterima')
            ->assertSee('Sudah diverifikasi')
            ->assertSee('tercatat di Riwayat Pembayaran')
            ->assertDontSee('Alasan penolakan');
    }

    public function test_pesanan_lunas_tanpa_riwayat_tidak_menampilkan_kartu_konfirmasi(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['status_pemesanan' => 'Selesai']);
        $this->bayar($p, 10_000_000);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertDontSee('Konfirmasi Pembayaran')
            ->assertDontSee('id="formKonfirmasi"', false);
    }

    public function test_pesanan_dibatalkan_hanya_menampilkan_riwayat_tanpa_form(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel, ['status_pemesanan' => 'Dibatalkan']);
        $this->konfirmasi($p, $pel, ['status' => KonfirmasiPembayaran::DITOLAK, 'alasan_tolak' => 'Pesanan dibatalkan']);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Riwayat Konfirmasi')->assertSee('Pesanan dibatalkan')
            ->assertDontSee('id="formKonfirmasi"', false)
            ->assertDontSee('Kirim Konfirmasi Pembayaran')
            ->assertDontSee('Konfirmasi terakhir Anda ditolak');   // tidak ada ajakan kirim ulang
    }

    public function test_galat_validasi_menampilkan_pesan_dan_mempertahankan_isian(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $url = route('pemesanan.status', $p);

        // DP di bawah target kebijakan: ditolak service dengan galat pada kolom nominal.
        $this->actingAs($pel, 'pelanggan')->from($url)->followingRedirects()
            ->post(route('pemesanan.konfirmasi.store', $p), $this->payload([
                'nominal' => 4_999_999, 'referensi' => 'REF-XYZ', 'catatan' => 'Catatan saya',
            ]))
            ->assertOk()
            ->assertSee('Konfirmasi belum terkirim')
            ->assertSee('Periksa kembali isian yang ditandai di bawah')
            ->assertSee('Nominal DP minimal ' . rupiah(5_000_000))
            ->assertSee('!border-red-400', false)
            // old(): isian dipertahankan.
            ->assertSee('value="4999999"', false)
            ->assertSee('value="REF-XYZ"', false)
            ->assertSee('value="Catatan saya"', false)
            ->assertSee('Pilih ulang file bukti');

        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
    }

    public function test_galat_validasi_bawaan_ditampilkan_di_bawah_kolomnya(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->actingAs($pel, 'pelanggan')->from(route('pemesanan.status', $p))->followingRedirects()
            ->post(route('pemesanan.konfirmasi.store', $p), $this->payload(['bukti_transfer' => null, 'kanal' => Pembayaran::KANAL_MANUAL]))
            ->assertOk()
            ->assertSee('Bukti pembayaran wajib diunggah untuk Transfer Manual dan QRIS.')
            ->assertSee('Konfirmasi belum terkirim');
    }

    public function test_galat_konfirmasi_ganda_tampil_di_kartu_walau_form_disembunyikan(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->konfirmasi($p, $pel);   // sudah ada yang menunggu

        $this->actingAs($pel, 'pelanggan')->from(route('pemesanan.status', $p))->followingRedirects()
            ->post(route('pemesanan.konfirmasi.store', $p), $this->payload())
            ->assertOk()
            ->assertSee('Konfirmasi belum terkirim')
            ->assertSee('Masih ada konfirmasi pembayaran yang menunggu verifikasi admin.')
            ->assertSee('Menunggu verifikasi admin')
            ->assertDontSee('id="formKonfirmasi"', false);

        $this->assertDatabaseCount('konfirmasi_pembayaran', 1);
    }

    public function test_pengiriman_berhasil_menampilkan_pesan_dan_konfirmasi_menunggu(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->actingAs($pel, 'pelanggan')->followingRedirects()
            ->post(route('pemesanan.konfirmasi.store', $p), $this->payload(['referensi' => 'REF-001']))
            ->assertOk()
            ->assertSee('Konfirmasi pembayaran terkirim dan menunggu verifikasi admin')
            ->assertSee('Menunggu verifikasi admin')
            ->assertSee('REF-001')
            ->assertDontSee('id="formKonfirmasi"', false);

        $this->assertDatabaseCount('konfirmasi_pembayaran', 1);
        $this->assertDatabaseCount('pembayaran', 0);   // belum dihitung sebagai pembayaran
    }

    /* =====================================================================
     *  ADMIN: detail pemesanan
     * ===================================================================== */

    private function halamanAdmin(Admin $admin, Pemesanan $p)
    {
        return $this->actingAs($admin, 'web')->get(route('admin.pemesanan.show', $p));
    }

    public function test_admin_tanpa_konfirmasi_tidak_menampilkan_kartu(): void
    {
        $p = $this->pesanan($this->pelanggan());

        $this->halamanAdmin($this->admin(), $p)->assertOk()
            ->assertDontSee('Konfirmasi Pembayaran Pelanggan');
    }

    public function test_admin_melihat_konfirmasi_menunggu_dengan_tombol_terima_dan_tolak(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $k = $this->konfirmasi($p, $pel, [
            'referensi' => '<b>REF-9</b>', 'catatan' => '<i>catatan</i>', 'bukti_transfer' => 'bukti-konfirmasi/a.png',
        ]);

        $this->halamanAdmin($this->admin(), $p)->assertOk()
            ->assertSee('Konfirmasi Pembayaran Pelanggan')
            ->assertSee('1 menunggu verifikasi')
            ->assertSee('DP · ' . rupiah(5_000_000))
            ->assertSee('oleh ' . $pel->nama)
            ->assertSee('action="' . route('admin.pemesanan.konfirmasi.terima', [$p, $k]) . '"', false)
            ->assertSee('action="' . route('admin.pemesanan.konfirmasi.tolak', [$p, $k]) . '"', false)
            ->assertSee('name="alasan_tolak"', false)
            ->assertSee('name="_konf" value="' . $k->id . '"', false)
            ->assertSee(route('admin.konfirmasi.bukti', $k), false)
            // Isi dari pelanggan ter-escape.
            ->assertSee(e('<b>REF-9</b>'), false)->assertDontSee('<b>REF-9</b>', false)
            ->assertSee(e('<i>catatan</i>'), false)->assertDontSee('<i>catatan</i>', false)
            // Tidak ada galat, formulir tolak tertutup.
            ->assertDontSee('Konfirmasi tidak dapat diproses')
            ->assertDontSee('data-terbuka="ya"', false);
    }

    public function test_admin_melihat_konfirmasi_yang_sudah_diproses_tanpa_tombol_aksi(): void
    {
        $admin = $this->admin();
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $ditolak = $this->konfirmasi($p, $pel, [
            'status' => KonfirmasiPembayaran::DITOLAK, 'alasan_tolak' => '<u>Nominal salah</u>',
            'diverifikasi_oleh' => $admin->id, 'diverifikasi_pada' => now(),
        ]);
        $diterima = $this->konfirmasi($p, $pel, [
            'status' => KonfirmasiPembayaran::DITERIMA, 'diverifikasi_oleh' => $admin->id, 'diverifikasi_pada' => now(),
        ]);

        $this->halamanAdmin($admin, $p)->assertOk()
            ->assertSee('Ditolak oleh Ike')
            ->assertSee('Alasan: ')->assertSee(e('<u>Nominal salah</u>'), false)->assertDontSee('<u>Nominal salah</u>', false)
            ->assertSee('Diterima oleh Ike')
            ->assertSee('sudah tercatat di Riwayat Pembayaran')
            ->assertDontSee('menunggu verifikasi')
            ->assertDontSee(route('admin.pemesanan.konfirmasi.terima', [$p, $ditolak]), false)
            ->assertDontSee(route('admin.pemesanan.konfirmasi.tolak', [$p, $diterima]), false);
    }

    public function test_galat_terima_karena_nominal_melebihi_sisa_tampil_jelas(): void
    {
        $admin = $this->admin();
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $k = $this->konfirmasi($p, $pel, ['nominal' => 5_000_000]);
        $this->bayar($p, 7_000_000);   // sisa tagihan menyusut jadi Rp 3.000.000

        $this->actingAs($admin, 'web')->from(route('admin.pemesanan.show', $p))->followingRedirects()
            ->post(route('admin.pemesanan.konfirmasi.terima', [$p, $k]))
            ->assertOk()
            ->assertSee('Konfirmasi tidak dapat diproses')
            ->assertSee('melebihi sisa tagihan saat ini (' . rupiah(3_000_000) . ')')
            // Konfirmasi tetap menunggu dan masih bisa ditolak.
            ->assertSee('1 menunggu verifikasi')
            ->assertSee('action="' . route('admin.pemesanan.konfirmasi.tolak', [$p, $k]) . '"', false);

        $this->assertSame(KonfirmasiPembayaran::MENUNGGU, $k->fresh()->status);
    }

    public function test_galat_terima_ulang_konfirmasi_yang_sudah_diproses_tampil(): void
    {
        $admin = $this->admin();
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $k = $this->konfirmasi($p, $pel, ['status' => KonfirmasiPembayaran::DITOLAK, 'alasan_tolak' => 'Salah']);

        $this->actingAs($admin, 'web')->from(route('admin.pemesanan.show', $p))->followingRedirects()
            ->post(route('admin.pemesanan.konfirmasi.terima', [$p, $k]))
            ->assertOk()
            ->assertSee('Konfirmasi tidak dapat diproses')
            ->assertSee('Konfirmasi ini sudah diproses (Ditolak) dan tidak dapat diubah lagi.');

        $this->assertDatabaseCount('pembayaran', 0);
    }

    public function test_galat_tolak_tanpa_alasan_tampil_dan_formulir_tolak_terbuka(): void
    {
        $admin = $this->admin();
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $k = $this->konfirmasi($p, $pel);

        $this->actingAs($admin, 'web')->from(route('admin.pemesanan.show', $p))->followingRedirects()
            ->post(route('admin.pemesanan.konfirmasi.tolak', [$p, $k]), ['_konf' => $k->id])
            ->assertOk()
            ->assertSee('Konfirmasi tidak dapat diproses')
            ->assertSee('Alasan penolakan wajib diisi agar pelanggan tahu apa yang perlu diperbaiki.')
            ->assertSee('data-terbuka="ya"', false)
            ->assertSee('!border-red-400', false);

        $this->assertSame(KonfirmasiPembayaran::MENUNGGU, $k->fresh()->status);
    }

    public function test_penolakan_berhasil_menampilkan_alasan_ter_escape(): void
    {
        $admin = $this->admin();
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $k = $this->konfirmasi($p, $pel);
        $alasan = '<script>x</script> Bukti buram';

        $this->actingAs($admin, 'web')->from(route('admin.pemesanan.show', $p))->followingRedirects()
            ->post(route('admin.pemesanan.konfirmasi.tolak', [$p, $k]), ['_konf' => $k->id, 'alasan_tolak' => $alasan])
            ->assertOk()
            ->assertSee('Konfirmasi pembayaran ditolak.')
            ->assertSee('Ditolak oleh Ike')
            ->assertSee(e($alasan), false)
            ->assertDontSee('<script>x</script>', false)
            ->assertDontSee('Konfirmasi tidak dapat diproses');

        // Alasan yang sama terlihat oleh pelanggan di halaman statusnya.
        $this->halamanStatus($pel, $p)->assertOk()->assertSee(e($alasan), false);
    }

    public function test_penerimaan_berhasil_menampilkan_pesan_dan_pembayaran_tercatat(): void
    {
        $admin = $this->admin();
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $k = $this->konfirmasi($p, $pel);

        $this->actingAs($admin, 'web')->from(route('admin.pemesanan.show', $p))->followingRedirects()
            ->post(route('admin.pemesanan.konfirmasi.terima', [$p, $k]))
            ->assertOk()
            ->assertSee('Konfirmasi diterima dan dicatat sebagai pembayaran')
            ->assertSee('Diterima oleh Ike')
            ->assertSee('sudah tercatat di Riwayat Pembayaran')
            ->assertSee('Transfer')                      // baris di Riwayat Pembayaran
            ->assertDontSee('Konfirmasi tidak dapat diproses')
            ->assertDontSee('menunggu verifikasi');

        $this->assertSame(5_000_000, $p->fresh()->terbayar());
    }
}
