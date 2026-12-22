<?php

namespace Tests\Feature;

use App\Models\{KonfirmasiPembayaran, Pelanggan, Pembayaran, Pemesanan, TransaksiPembayaran};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MenyiapkanDataPembayaran;
use Tests\TestCase;

/**
 * Tombol "Buat VA otomatis", info dan tenggat VA aktif, serta pemberitahuan baca-saja di halaman status pesanan pelanggan
 * (client/status.blade.php + <x-va-dinamis> + VirtualAccountController). Total biaya uji Rp 10.000.000, DP 50% = Rp 5.000.000.
 * Aturan tagihannya sendiri diuji rinci di VirtualAccountDinamisServiceTest; di sini yang dibuktikan: kapan kartu tampil atau
 * tersembunyi, kepemilikan, validasi, dan bahwa VA statis, QRIS, dan konfirmasi manual tetap ada.
 */
class VirtualAccountKlienTest extends TestCase
{
    use RefreshDatabase;
    use MenyiapkanDataPembayaran;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanKonfigurasiGateway();
    }

    /* ---------- Pembantu ---------- */

    private function pemilik(Pemesanan $p): Pelanggan
    {
        return Pelanggan::findOrFail($p->pelanggan_id);
    }

    private function halamanStatus(Pemesanan $p)
    {
        return $this->actingAs($this->pemilik($p), 'pelanggan')->get(route('pemesanan.status', $p));
    }

    /** Tekan tombol "Buat VA otomatis" sebagai pemilik pesanan. */
    private function buat(Pemesanan $p, array $o = [])
    {
        return $this->actingAs($this->pemilik($p), 'pelanggan')->from(route('pemesanan.status', $p))
            ->post(route('pemesanan.va.store', $p), $o + ['jenis_va' => 'DP', 'bank_va' => 'BCA']);
    }

    private function tenggat(TransaksiPembayaran $t): string
    {
        return $t->kedaluwarsa_pada->copy()->timezone('Asia/Jakarta')->translatedFormat('l, j F Y, H:i') . ' WIB';
    }

    /* ---------- Kapan kartu tampil ---------- */

    public function test_tombol_tampil_saat_gateway_aktif_dan_cara_bayar_lain_tetap_ada(): void
    {
        $p = $this->buatPesanan();

        $this->halamanStatus($p)->assertOk()
            ->assertSee('id="va-dinamis"', false)
            ->assertSee('Virtual Account otomatis')
            ->assertSee('Buat VA otomatis')
            ->assertSee('name="jenis_va"', false)
            ->assertSee('name="bank_va"', false)
            ->assertSee('DP · ' . rupiah(5_000_000))
            ->assertSee('Pelunasan · ' . rupiah(10_000_000))
            ->assertSee(route('pemesanan.va.store', $p), false)
            // VA statis, QRIS, dan konfirmasi manual tidak berubah.
            ->assertSee('id="va-statis"', false)
            ->assertSee('id="boxQris"', false)
            ->assertSee('id="formKonfirmasi"', false)
            ->assertSee(route('pemesanan.konfirmasi.store', $p), false);
    }

    public function test_kartu_tersembunyi_saat_gateway_nonaktif_tetapi_cara_bayar_lain_tetap_ada(): void
    {
        config(['pembayaran.gateway.driver' => 'off']);
        $p = $this->buatPesanan();

        $this->halamanStatus($p)->assertOk()
            ->assertDontSee('id="va-dinamis"', false)
            ->assertDontSee('Buat VA otomatis')
            ->assertSee('id="va-statis"', false)
            ->assertSee('id="boxQris"', false)
            ->assertSee('id="formKonfirmasi"', false);
    }

    public function test_kartu_tersembunyi_saat_perlu_penawaran(): void
    {
        $p = $this->buatPesanan();
        $this->menungguHarga($p);

        $this->halamanStatus($p)->assertOk()
            ->assertSee('Menunggu penetapan harga')
            ->assertDontSee('id="va-dinamis"', false)
            ->assertDontSee('Buat VA otomatis')
            ->assertDontSee('id="formKonfirmasi"', false);
    }

    public function test_kartu_tersembunyi_saat_sisa_tagihan_habis(): void
    {
        $p = $this->buatPesanan();
        $this->catatTunai($p, 10_000_000);

        $this->halamanStatus($p)->assertOk()
            ->assertDontSee('id="va-dinamis"', false)
            ->assertDontSee('Buat VA otomatis');
    }

    public function test_kartu_tersembunyi_saat_pesanan_dibatalkan(): void
    {
        $p = $this->buatPesanan(['status_pemesanan' => 'Dibatalkan']);

        $this->halamanStatus($p)->assertOk()
            ->assertDontSee('id="va-dinamis"', false)
            ->assertDontSee('Buat VA otomatis');
    }

    public function test_kartu_tersembunyi_saat_ada_konfirmasi_manual_menunggu(): void
    {
        $p = $this->buatPesanan();
        KonfirmasiPembayaran::create([
            'pemesanan_id' => $p->id, 'pelanggan_id' => $p->pelanggan_id, 'jenis_pembayaran' => 'DP',
            'kanal' => Pembayaran::KANAL_MANUAL, 'nominal' => 5_000_000, 'tanggal_bayar' => today()->toDateString(),
            'status' => KonfirmasiPembayaran::MENUNGGU,
        ]);

        $this->halamanStatus($p)->assertOk()
            ->assertSee('Menunggu verifikasi admin')
            ->assertDontSee('id="va-dinamis"', false)
            ->assertDontSee('Buat VA otomatis');
    }

    /* ---------- Penerbitan VA ---------- */

    public function test_menekan_tombol_menerbitkan_va_dp_dan_menampilkan_nomor_serta_tenggat(): void
    {
        $p = $this->buatPesanan();

        $this->buat($p)->assertRedirect(route('pemesanan.status', $p) . '#va-dinamis')->assertSessionHas('ok');

        $t = TransaksiPembayaran::sole();
        $this->assertSame($p->id, (int) $t->pemesanan_id);
        $this->assertSame('DP', $t->jenis);
        $this->assertSame(5_000_000, (int) $t->nominal);
        $this->assertSame('BCA', $t->bank);
        $this->assertSame(TransaksiPembayaran::MENUNGGU, $t->status);
        $this->assertNotNull($t->nomor_va);

        $this->halamanStatus($p)->assertOk()
            ->assertSee(trim(chunk_split($t->nomor_va, 4, ' ')))
            ->assertSee('data-salin-dinamis="' . $t->nomor_va . '"', false)
            ->assertSee('BCA · DP')
            ->assertSee(rupiah(5_000_000))
            ->assertSee('Bayar sebelum')
            ->assertSee($this->tenggat($t))
            ->assertSee('Ganti jenis tagihan atau bank')
            ->assertSee('Buat VA baru')
            // Konfirmasi manual tetap tersedia berdampingan dengan VA aktif.
            ->assertSee('id="formKonfirmasi"', false);
    }

    public function test_pelunasan_ditagih_sebesar_sisa_dan_nominal_dari_browser_diabaikan(): void
    {
        $p = $this->buatPesanan();

        $this->buat($p, ['jenis_va' => 'Pelunasan', 'bank_va' => 'BNI', 'nominal' => 1])->assertSessionHasNoErrors();

        $t = TransaksiPembayaran::sole();
        $this->assertSame('Pelunasan', $t->jenis);
        $this->assertSame(10_000_000, (int) $t->nominal);
        $this->assertSame('BNI', $t->bank);
    }

    public function test_klik_ganda_memakai_va_yang_sama(): void
    {
        $p = $this->buatPesanan();

        $this->buat($p)->assertSessionHasNoErrors();
        $this->buat($p)->assertSessionHasNoErrors();

        $this->assertSame(1, TransaksiPembayaran::count());
    }

    public function test_va_kedaluwarsa_tidak_ditampilkan_dan_tombol_kembali_muncul(): void
    {
        $p = $this->buatPesanan();
        $t = $this->buatTagihan($p, ['kedaluwarsa_pada' => now()->subHour()]);

        $this->halamanStatus($p)->assertOk()
            ->assertDontSee('data-salin-dinamis="' . $t->nomor_va . '"', false)
            ->assertDontSee('Bayar sebelum')
            ->assertSee('Buat VA otomatis');
    }

    /* ---------- Penolakan ---------- */

    public function test_jenis_dan_bank_tidak_valid_ditolak_dengan_pesan_di_kartu(): void
    {
        $p = $this->buatPesanan();

        $this->buat($p, ['jenis_va' => 'Cicilan'])->assertSessionHasErrors('jenis_va');
        $this->buat($p, ['bank_va' => 'BSI'])->assertSessionHasErrors('bank_va');
        $this->buat($p, ['jenis_va' => '', 'bank_va' => ''])->assertSessionHasErrors(['jenis_va', 'bank_va']);
        $this->assertSame(0, TransaksiPembayaran::count());

        $this->actingAs($this->pemilik($p), 'pelanggan')->from(route('pemesanan.status', $p))->followingRedirects()
            ->post(route('pemesanan.va.store', $p), ['jenis_va' => 'Cicilan', 'bank_va' => 'BCA'])
            ->assertOk()
            ->assertSee('Virtual Account belum dapat dibuat')
            ->assertSee('Jenis tagihan tidak dikenal.');
    }

    public function test_pesanan_perlu_penawaran_ditolak_saat_dikirim_langsung(): void
    {
        $p = $this->buatPesanan();
        $this->menungguHarga($p);

        $this->buat($p)->assertSessionHasErrors('va');

        $this->assertSame(0, TransaksiPembayaran::count());
    }

    public function test_gateway_nonaktif_ditolak_dan_galatnya_tetap_terlihat_walau_kartu_tersembunyi(): void
    {
        config(['pembayaran.gateway.driver' => 'off']);
        $p = $this->buatPesanan();

        $this->actingAs($this->pemilik($p), 'pelanggan')->from(route('pemesanan.status', $p))->followingRedirects()
            ->post(route('pemesanan.va.store', $p), ['jenis_va' => 'DP', 'bank_va' => 'BCA'])
            ->assertOk()
            ->assertSee('Virtual Account belum dapat dibuat')
            ->assertSee('Pembayaran Virtual Account otomatis belum diaktifkan.')
            ->assertDontSee('id="va-dinamis"', false);

        $this->assertSame(0, TransaksiPembayaran::count());
    }

    public function test_pesanan_akun_lain_ditolak_403_dan_tidak_membuat_va(): void
    {
        $p = $this->buatPesanan();
        $orangLain = Pelanggan::create(['nama' => 'Budi', 'email' => 'budi@ikes.test', 'no_hp' => '0812-1111-2222', 'password' => bcrypt('rahasia123')]);

        $this->actingAs($orangLain, 'pelanggan')
            ->post(route('pemesanan.va.store', $p), ['jenis_va' => 'DP', 'bank_va' => 'BCA'])
            ->assertForbidden();

        // Kode yang tidak ada mendapat respons yang sama, sehingga kode orang lain tidak bisa ditebak.
        $this->actingAs($orangLain, 'pelanggan')
            ->post(route('pemesanan.va.store', 'IKG-2026-999'), ['jenis_va' => 'DP', 'bank_va' => 'BCA'])
            ->assertForbidden();

        $this->assertSame(0, TransaksiPembayaran::count());
    }

    public function test_tamu_diarahkan_ke_halaman_masuk(): void
    {
        $p = $this->buatPesanan();

        $this->post(route('pemesanan.va.store', $p), ['jenis_va' => 'DP', 'bank_va' => 'BCA'])
            ->assertRedirect(route('pelanggan.login'));

        $this->assertSame(0, TransaksiPembayaran::count());
    }

    /* ---------- Pemberitahuan baca-saja di luar $bisaKirim ---------- */

    public function test_pembayaran_perlu_ditinjau_diberitahukan_tanpa_membocorkan_catatan_internal(): void
    {
        $p = $this->buatPesanan(['status_pemesanan' => 'Dibatalkan']);
        $t = $this->buatTagihan($p, [
            'status' => TransaksiPembayaran::PERLU_DITINJAU, 'dibayar_pada' => now(), 'catatan_tinjau' => 'CATATAN-INTERNAL-RAHASIA',
        ]);

        // Pesanan sudah dibatalkan (tidak lagi $bisaKirim), tetapi pelanggan yang sudah membayar tetap mendapat kabar.
        $this->halamanStatus($p)->assertOk()
            ->assertSee('Pembayaran sedang ditinjau')
            ->assertSee($t->order_id)
            ->assertSee(rupiah(5_000_000))
            ->assertSee('Anda tidak perlu membayar lagi')
            ->assertDontSee('CATATAN-INTERNAL-RAHASIA')
            ->assertDontSee('id="va-dinamis"', false);
    }

    public function test_dana_dikembalikan_diberitahukan_tanpa_membocorkan_catatan_admin(): void
    {
        $p = $this->buatPesanan(['status_pemesanan' => 'Dibatalkan']);
        $this->buatTagihan($p, [
            'status' => TransaksiPembayaran::DIKEMBALIKAN, 'dibayar_pada' => now()->subDay(),
            'tanggal_dikembalikan' => today()->toDateString(), 'catatan_keputusan' => 'REF-BANK-RAHASIA-123',
        ]);

        $this->halamanStatus($p)->assertOk()
            ->assertSee('Dana Virtual Account dikembalikan')
            ->assertSee('sudah dikembalikan kepada Anda')
            ->assertDontSee('REF-BANK-RAHASIA-123')
            ->assertDontSee('Pembayaran sedang ditinjau');
    }

    public function test_tanpa_transaksi_perlu_ditinjau_tidak_ada_pemberitahuan(): void
    {
        $p = $this->buatPesanan();
        $this->buatTagihan($p);   // Menunggu: bukan perkara tinjauan

        $this->halamanStatus($p)->assertOk()
            ->assertDontSee('Pembayaran sedang ditinjau')
            ->assertDontSee('Dana Virtual Account dikembalikan');
    }
}
