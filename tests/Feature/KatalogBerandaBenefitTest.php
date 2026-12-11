<?php

namespace Tests\Feature;

use App\Models\Layanan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Katalog publik dan beranda: benefit layanan, fleksibilitas harga (tetap / mulai dari + catatan), tombol "Pesan Sekarang",
 * dan tautan konsultasi WhatsApp yang menyertakan nama paket. Layanan lama (tanpa benefit dan catatan) harus tetap tampil aman.
 */
class KatalogBerandaBenefitTest extends TestCase
{
    use RefreshDatabase;

    private function layanan(array $o = []): Layanan
    {
        return Layanan::create(array_merge([
            'nama' => 'Paket Uji', 'kategori' => 'Wedding', 'deskripsi' => 'Deskripsi uji', 'harga' => 25_000_000,
        ], $o));
    }

    public function test_katalog_menampilkan_benefit_label_harga_catatan_dan_tombol_aksi(): void
    {
        config(['ikes.wa_number' => '6281234500000']);
        $l = $this->layanan([
            'nama' => 'Wedding Royal', 'satuan' => '/ acara', 'tipe_harga' => 'mulai_dari',
            'catatan_harga' => 'Bisa disesuaikan jumlah tamu & dekorasi',
            'benefit' => ['Dekorasi pelaminan 6 meter', 'MC & Sound system', 'Rias pengantin'],
        ]);

        $this->get('/katalog')->assertOk()
            ->assertSeeInOrder(['Wedding Royal', 'Benefit Paket', 'Dekorasi pelaminan 6 meter', 'MC & Sound system', 'Rias pengantin'])
            ->assertSee('Mulai dari ' . rupiah(25_000_000) . ' / acara')
            ->assertSee('Harga bisa disesuaikan')
            ->assertSee('Bisa disesuaikan jumlah tamu & dekorasi')
            ->assertSee('data-catatan-harga', false)
            ->assertDontSee('Lihat semua benefit')                                         // 3 poin: tidak perlu dilipat
            // Tombol Pesan Sekarang tetap menuju rute pemesanan dengan paket terpilih.
            ->assertSee('Pesan Sekarang')
            ->assertSee(route('pemesanan.create', ['layanan' => $l->id]), false)
            // Tombol konsultasi: WhatsApp owner + nama paket (sudah di-URL-encode) + ajakan menyesuaikan harga.
            ->assertSee('Konsultasi &amp; Sesuaikan Harga', false)
            ->assertSee('https://wa.me/6281234500000?text=', false)
            ->assertSee(rawurlencode('Wedding Royal'), false)
            ->assertSee(rawurlencode('penyesuaian harganya'), false);
    }

    public function test_layanan_harga_tetap_tanpa_benefit_dan_catatan_tampil_aman(): void
    {
        $l = $this->layanan(['nama' => 'Nasi Box Premium', 'kategori' => 'Catering', 'harga' => 75_000, 'satuan' => '/ porsi']);

        $this->get('/katalog')->assertOk()
            ->assertSee('Nasi Box Premium')
            ->assertSee(rupiah(75_000) . ' / porsi')
            ->assertSee('Harga tetap')
            ->assertDontSee('Mulai dari ' . rupiah(75_000))
            ->assertDontSee('Harga bisa disesuaikan')
            ->assertDontSee('Benefit Paket')
            ->assertDontSee('data-benefit', false)
            ->assertDontSee('data-catatan-harga', false)
            ->assertSee('Pesan Sekarang')
            ->assertSee(route('pemesanan.create', ['layanan' => $l->id]), false)
            ->assertSee('Konsultasi Paket')
            ->assertSee(rawurlencode('Nasi Box Premium'), false)
            ->assertDontSee(rawurlencode('penyesuaian harganya'), false);                // pesan harga tetap tidak menawarkan penyesuaian
    }

    public function test_catatan_harga_kosong_atau_hanya_spasi_tidak_dirender(): void
    {
        $this->layanan(['nama' => 'Paket Spasi', 'tipe_harga' => 'mulai_dari', 'catatan_harga' => '   ', 'benefit' => ['', '  ']]);

        $this->get('/katalog')->assertOk()
            ->assertSee('Paket Spasi')
            ->assertSee('Harga bisa disesuaikan')                                        // jenis harga tetap tampil
            ->assertDontSee('data-catatan-harga', false)
            ->assertDontSee('data-benefit', false);
    }

    public function test_benefit_lebih_dari_empat_dilipat_tetapi_semuanya_ada_di_halaman(): void
    {
        $this->layanan(['nama' => 'Paket Lengkap', 'benefit' => ['Poin Satu', 'Poin Dua', 'Poin Tiga', 'Poin Empat', 'Poin Lima', 'Poin Enam']]);

        $this->get('/katalog')->assertOk()
            ->assertSeeInOrder(['Poin Satu', 'Poin Dua', 'Poin Tiga', 'Poin Empat', 'Lihat semua benefit (+2)', 'Poin Lima', 'Poin Enam'])
            ->assertSee('<details', false);
    }

    public function test_paket_diskon_menampilkan_harga_coret_dan_persen_hemat(): void
    {
        $this->layanan(['nama' => 'Paket Promo', 'harga' => 45_000, 'harga_normal' => 100_000]);

        $this->get('/katalog')->assertOk()
            ->assertSeeInOrder(['Paket Promo', rupiah(100_000), 'Hemat 55%', rupiah(45_000)])
            ->assertSee('data-harga-normal', false);
    }

    public function test_tanpa_diskon_atau_harga_normal_tidak_lebih_besar_tidak_ada_harga_coret(): void
    {
        $this->layanan(['nama' => 'Tanpa Normal']);
        $this->layanan(['nama' => 'Normal Sama', 'harga' => 50_000, 'harga_normal' => 50_000]);

        $this->get('/katalog')->assertOk()
            ->assertDontSee('data-harga-normal', false)
            ->assertDontSee('data-hemat', false);
    }

    public function test_lencana_memakai_label_atau_rekomendasi_untuk_unggulan(): void
    {
        $this->layanan(['nama' => 'Biasa']);
        $this->get('/katalog')->assertOk()->assertDontSee('data-lencana', false);

        $this->layanan(['nama' => 'Unggul', 'unggulan' => true]);
        $this->layanan(['nama' => 'Berlabel', 'label' => 'Favorit']);
        $this->get('/katalog')->assertOk()->assertSee('Rekomendasi')->assertSee('Favorit');
    }

    public function test_tepat_empat_benefit_tidak_memakai_lipatan(): void
    {
        $this->layanan(['benefit' => ['A satu', 'B dua', 'C tiga', 'D empat']]);

        $this->get('/katalog')->assertOk()
            ->assertSee('D empat')
            ->assertDontSee('Lihat semua benefit')
            ->assertDontSee('<details', false);
    }

    public function test_benefit_catatan_dan_nama_paket_di_escape(): void
    {
        $this->layanan([
            'nama' => 'Paket <b>Tebal</b>', 'tipe_harga' => 'mulai_dari',
            'catatan_harga' => '<script>alert("catatan")</script>',
            'benefit' => ['<script>alert(1)</script>', 'Poin <i>miring</i>'],
        ]);

        $this->get('/katalog')->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<script>alert("catatan")</script>', false)
            ->assertDontSee('<b>Tebal</b>', false)
            ->assertDontSee('<i>miring</i>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertSee('Poin &lt;i&gt;miring&lt;/i&gt;', false)
            ->assertSee(rawurlencode('<b>Tebal</b>'), false);                           // di tautan WhatsApp nama juga ter-encode
    }

    public function test_filter_kategori_dan_pencarian_tetap_ada_dan_benefit_ikut_dicari(): void
    {
        $this->layanan(['nama' => 'Paket Cari', 'benefit' => ['Rias Pengantin Muslimah']]);
        $this->layanan(['nama' => 'Prasmanan', 'kategori' => 'Catering', 'harga' => 50_000]);

        $this->get('/katalog')->assertOk()
            ->assertSee('id="tabs"', false)->assertSee('id="q"', false)->assertSee('id="empty"', false)
            ->assertSee('Semua Paket')
            ->assertSee('data-kat="Wedding"', false)->assertSee('data-kat="Catering"', false)
            ->assertSee('data-txt="paket cari deskripsi uji rias pengantin muslimah"', false);
    }

    public function test_katalog_hanya_menampilkan_layanan_aktif_beserta_benefitnya(): void
    {
        $this->layanan(['nama' => 'Paket Aktif', 'benefit' => ['Benefit Aktif']]);
        $this->layanan(['nama' => 'Paket Mati', 'aktif' => false, 'benefit' => ['Benefit Tersembunyi'], 'catatan_harga' => 'Catatan Tersembunyi']);

        $this->get('/katalog')->assertOk()
            ->assertSee('Benefit Aktif')
            ->assertDontSee('Paket Mati')
            ->assertDontSee('Benefit Tersembunyi')
            ->assertDontSee('Catatan Tersembunyi');
    }

    public function test_katalog_memuat_ajakan_konsultasi_umum_ke_whatsapp(): void
    {
        config(['ikes.wa_number' => '6281234500000']);

        // Tanpa layanan sekalipun, ajakan konsultasi tetap ada.
        $this->get('/katalog')->assertOk()
            ->assertSee('data-konsultasi-umum', false)
            ->assertSee('Konsultasi via WhatsApp')
            ->assertSee('https://wa.me/6281234500000?text=', false);
    }

    public function test_beranda_menampilkan_benefit_fleksibilitas_harga_dan_tombol_aksi_pada_unggulan(): void
    {
        config(['ikes.wa_number' => '6281234500000']);
        $u = $this->layanan([
            'nama' => 'Unggulan Emas', 'unggulan' => true, 'urutan' => 1, 'satuan' => '/ acara',
            'tipe_harga' => 'mulai_dari', 'catatan_harga' => 'Menyesuaikan jumlah undangan',
            'benefit' => ['Dekorasi lengkap', 'Makeup artist'],
        ]);
        $biasa = $this->layanan(['nama' => 'Paket Biasa', 'benefit' => ['Benefit Non Unggulan']]);

        $this->get('/')->assertOk()
            ->assertSeeInOrder(['Unggulan Emas', 'Benefit Paket', 'Dekorasi lengkap', 'Makeup artist'])
            ->assertSee('Mulai dari ' . rupiah(25_000_000) . ' / acara')
            ->assertSee('Harga bisa disesuaikan')
            ->assertSee('Menyesuaikan jumlah undangan')
            ->assertSee(route('pemesanan.create', ['layanan' => $u->id]), false)
            ->assertSee('https://wa.me/6281234500000?text=', false)
            ->assertSee(rawurlencode('Unggulan Emas'), false)
            ->assertDontSee('Paket Biasa')
            ->assertDontSee('Benefit Non Unggulan')
            ->assertDontSee(route('pemesanan.create', ['layanan' => $biasa->id]), false);
    }

    public function test_beranda_dengan_layanan_unggulan_lama_tanpa_benefit_tetap_aman(): void
    {
        $this->layanan(['nama' => 'Unggulan Lama', 'unggulan' => true, 'kategori' => 'Catering', 'harga' => 60_000, 'satuan' => '/ porsi']);

        $this->get('/')->assertOk()
            ->assertSee('Unggulan Lama')
            ->assertSee(rupiah(60_000) . ' / porsi')
            ->assertSee('Harga tetap')
            ->assertDontSee('data-benefit', false)
            ->assertDontSee('data-catatan-harga', false)
            ->assertSee('Konsultasi Paket');
    }

    public function test_tombol_pesan_sekarang_di_hero_beranda_tetap_menuju_rute_pemesanan(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('Pesan Sekarang')
            ->assertSee(route('pemesanan.create'), false)
            ->assertSee(route('katalog'), false);
    }

    public function test_tombol_pesan_sekarang_untuk_tamu_mengarah_ke_login_dengan_tujuan_tersimpan(): void
    {
        $l = $this->layanan();

        // Alur yang sudah ada tidak berubah: tamu diarahkan masuk, lalu kembali ke paket yang dipilih.
        $tujuan = route('pemesanan.create', ['layanan' => $l->id]);
        $this->get($tujuan)->assertRedirect(route('pelanggan.login'))->assertSessionHas('pelanggan.intended', $tujuan);
    }
}
