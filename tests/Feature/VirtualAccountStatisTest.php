<?php

namespace Tests\Feature;

use App\Models\{Klien, KonfirmasiPembayaran, Pelanggan, Pembayaran, Pemesanan};
use App\Services\VirtualAccountStatisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Instruksi Virtual Account STATIS di halaman status pesanan pelanggan (client/status.blade.php + <x-va-statis>).
 * Yang diuji: daftar dari config/pembayaran.php tampil benar, kanal kosong dilewati, semua output ter-escape,
 * tombol salin memakai nomor berisi digit saja, dan form konfirmasi (old(), galat validasi) tetap berjalan.
 * Total biaya uji Rp 10.000.000, DP 50% = Rp 5.000.000.
 */
class VirtualAccountStatisTest extends TestCase
{
    use RefreshDatabase;

    private int $akun = 0;
    private int $urut = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ikes.fonnte_token' => null, 'ikes.dp_persen' => 50,
            // VA otomatis dimatikan agar PEMBAYARAN_GATEWAY di .env lokal tidak memengaruhi tes VA statis
            // (kartu VA otomatis memuat "data-salin-dinamis").
            'pembayaran.gateway.driver' => 'off',
            'ikes.rekening' => ['bank' => null, 'nomor' => null, 'atas_nama' => null],
            'pembayaran.virtual_account' => [
                'bca' => ['bank' => 'Bank Uji Satu', 'nomor' => '8077 1234 5678 90', 'atas_nama' => 'Ike Gallery Uji', 'catatan' => 'Isi nominal sesuai tagihan'],
                'bni' => ['bank' => 'Bank Uji Dua', 'nomor' => '98812345678', 'atas_nama' => null, 'catatan' => null],
                'bri' => ['bank' => 'Bank Uji Tiga', 'nomor' => null, 'atas_nama' => 'Ike Gallery Uji', 'catatan' => null],
            ],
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

    private function bayar(Pemesanan $p, int $nominal): void
    {
        $p->pembayaran()->create(['jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => $nominal, 'tanggal_bayar' => today()->toDateString()]);
        $p->refreshPembayaran();
    }

    private function konfirmasiMenunggu(Pemesanan $p, Pelanggan $pel): KonfirmasiPembayaran
    {
        return KonfirmasiPembayaran::create([
            'pemesanan_id' => $p->id, 'pelanggan_id' => $pel->id, 'jenis_pembayaran' => 'DP',
            'kanal' => Pembayaran::KANAL_MANUAL, 'nominal' => 5_000_000, 'tanggal_bayar' => today()->toDateString(),
            'status' => KonfirmasiPembayaran::MENUNGGU,
        ]);
    }

    private function halamanStatus(Pelanggan $pel, Pemesanan $p)
    {
        return $this->actingAs($pel, 'pelanggan')->get(route('pemesanan.status', $p));
    }

    private function bukti(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('bukti.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        ));
    }

    /* ---------- Tampilan daftar VA ---------- */

    public function test_daftar_va_statis_tampil_di_halaman_status_pemilik(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Bayar lewat Virtual Account')
            // Kanal pertama: nama bank, nomor dikelompokkan 4 digit, atas nama, catatan, dan tombol salin berisi digit saja.
            ->assertSee('Bank Uji Satu')
            ->assertSee('8077 1234 5678 90')
            ->assertSee('a.n. Ike Gallery Uji')
            ->assertSee('Isi nominal sesuai tagihan')
            ->assertSee('data-salin="80771234567890"', false)
            // Kanal kedua tanpa atas nama/catatan tetap tampil rapi.
            ->assertSee('Bank Uji Dua')
            ->assertSee('9881 2345 678')
            ->assertSee('data-salin="98812345678"', false)
            ->assertSee('Salin nomor')
            ->assertSee('aria-label="Salin nomor Virtual Account Bank Uji Satu"', false)
            // Instruksi singkat merujuk kode pesanan.
            ->assertSee('sesuai pesanan ' . $p->kode)
            // Kanal tanpa nomor dilewati, form konfirmasi tetap ada.
            ->assertDontSee('Bank Uji Tiga')
            ->assertSee('id="formKonfirmasi"', false);
    }

    public function test_kanal_belum_dikonfigurasi_dilewati_tanpa_galat(): void
    {
        config(['pembayaran.virtual_account' => [
            'bca' => ['bank' => 'Bank Uji Satu', 'nomor' => null],
            'bni' => ['bank' => 'Bank Uji Dua', 'nomor' => '   '],
            'bri' => ['bank' => 'Bank Uji Tiga', 'nomor' => 'tanpa digit'],
            'mandiri' => ['bank' => 'Bank Uji Empat', 'nomor' => '1122334455'],
        ]]);
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Bank Uji Empat')->assertSee('1122 3344 55')
            ->assertDontSee('Bank Uji Satu')->assertDontSee('Bank Uji Dua')->assertDontSee('Bank Uji Tiga');
    }

    public function test_tanpa_kanal_terkonfigurasi_menampilkan_pesan_aman_dan_form_tetap_ada(): void
    {
        config(['pembayaran.virtual_account' => ['bca' => ['bank' => 'BCA', 'nomor' => null]]]);
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Nomor Virtual Account belum tersedia saat ini')
            ->assertSee(e($p->waTanyaUrl()), false)
            ->assertDontSee('data-salin', false)
            ->assertSee('id="formKonfirmasi"', false);
    }

    public function test_va_tersembunyi_saat_pesanan_tidak_bisa_menerima_pembayaran(): void
    {
        // Konfirmasi sedang menunggu verifikasi: form tertutup, begitu pula instruksi VA.
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->konfirmasiMenunggu($p, $pel);
        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee('Menunggu verifikasi admin')
            ->assertDontSee('Bayar lewat Virtual Account')->assertDontSee('data-salin', false);

        // Pesanan dibatalkan.
        $pel2 = $this->pelanggan();
        $p2 = $this->pesanan($pel2, ['status_pemesanan' => 'Dibatalkan']);
        $this->halamanStatus($pel2, $p2)->assertOk()
            ->assertDontSee('Bayar lewat Virtual Account')->assertDontSee('data-salin', false);

        // Pesanan sudah lunas.
        $pel3 = $this->pelanggan();
        $p3 = $this->pesanan($pel3, ['status_pemesanan' => 'Selesai']);
        $this->bayar($p3, 10_000_000);
        $this->halamanStatus($pel3, $p3)->assertOk()
            ->assertDontSee('Bayar lewat Virtual Account')->assertDontSee('data-salin', false);
    }

    /* ---------- Keamanan output ---------- */

    public function test_semua_output_va_ter_escape(): void
    {
        $bank = 'BCA" onfocus="alert(1)';
        $nama = '<script>alert("a")</script>';
        $catatan = '<i>catatan</i>';
        config(['pembayaran.virtual_account' => ['x' => [
            'bank' => $bank, 'nomor' => '<b>8077</b>-12 34', 'atas_nama' => $nama, 'catatan' => $catatan,
        ]]]);
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->halamanStatus($pel, $p)->assertOk()
            ->assertSee(e($bank), false)->assertDontSee('onfocus="alert(1)', false)
            ->assertSee(e($nama), false)->assertDontSee($nama, false)
            ->assertSee(e($catatan), false)->assertDontSee($catatan, false)
            // Nomor hanya berisi digit: tag dan tanda baca dibuang, sehingga aman dipakai di atribut data-salin.
            ->assertSee('data-salin="80771234"', false)
            ->assertSee('8077 1234')
            ->assertDontSee('<b>8077</b>', false);
    }

    /* ---------- Selaras dengan form konfirmasi ---------- */

    public function test_galat_validasi_tetap_menampilkan_va_dan_mempertahankan_isian(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->actingAs($pel, 'pelanggan')->from(route('pemesanan.status', $p))->followingRedirects()
            ->post(route('pemesanan.konfirmasi.store', $p), [
                'jenis_pembayaran' => 'DP', 'kanal' => Pembayaran::KANAL_MANUAL, 'nominal' => 4_999_999,
                'tanggal_bayar' => now('Asia/Jakarta')->toDateString(), 'referensi' => 'REF-XYZ',
                'catatan' => 'Catatan saya', 'bukti_transfer' => $this->bukti(),
            ])
            ->assertOk()
            ->assertSee('Konfirmasi belum terkirim')
            ->assertSee('Nominal DP minimal ' . rupiah(5_000_000))
            // Instruksi VA tetap terlihat di samping form.
            ->assertSee('Bayar lewat Virtual Account')->assertSee('8077 1234 5678 90')
            // old(): isian dipertahankan.
            ->assertSee('value="4999999"', false)
            ->assertSee('value="REF-XYZ"', false)
            ->assertSee('value="Catatan saya"', false);

        $this->assertDatabaseCount('konfirmasi_pembayaran', 0);
    }

    /* ---------- Service ---------- */

    public function test_service_merapikan_nomor_dan_melewati_kanal_tidak_valid(): void
    {
        config(['pembayaran.virtual_account' => [
            'bca' => ['bank' => 'BCA', 'nomor' => '8077-1234 5678 90', 'atas_nama' => '  Ike  ', 'catatan' => ''],
            'bni' => ['nomor' => '98812345678'],                         // tanpa nama bank: pakai kunci kapital
            'bri' => 'bukan-array',
            'mandiri' => ['bank' => 'Mandiri', 'nomor' => str_repeat('1', 31)],   // terlalu panjang
            'lain' => ['bank' => 'Lain', 'nomor' => ['array']],
        ]]);

        $d = app(VirtualAccountStatisService::class)->daftar();

        $this->assertSame(['bca', 'bni'], array_column($d, 'kunci'));
        $this->assertSame('80771234567890', $d[0]['nomor']);
        $this->assertSame('8077 1234 5678 90', $d[0]['nomor_tampil']);
        $this->assertSame('Ike', $d[0]['atas_nama']);
        $this->assertNull($d[0]['catatan']);
        $this->assertSame('BNI', $d[1]['bank']);
        $this->assertNull($d[1]['atas_nama']);
    }

    public function test_service_mengembalikan_daftar_kosong_bila_konfigurasi_tidak_valid(): void
    {
        config(['pembayaran.virtual_account' => null]);
        $this->assertSame([], app(VirtualAccountStatisService::class)->daftar());

        config(['pembayaran.virtual_account' => []]);
        $this->assertSame([], app(VirtualAccountStatisService::class)->daftar());
    }
}
