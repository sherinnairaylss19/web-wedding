<?php

namespace Tests\Feature;

use App\Models\Layanan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Halaman detail layanan: harga diskon/reguler, benefit lengkap, tombol aksi, dan keamanan data kosong. */
class DetailLayananTest extends TestCase
{
    use RefreshDatabase;

    private function layanan(array $o = []): Layanan
    {
        return Layanan::create(array_merge([
            'nama' => 'Paket Detail', 'kategori' => 'Catering', 'deskripsi' => 'Deskripsi uji', 'harga' => 45_000, 'satuan' => '/ porsi',
        ], $o));
    }

    public function test_detail_menampilkan_diskon_semua_benefit_dan_tombol_aksi(): void
    {
        $l = $this->layanan(['harga_normal' => 60_000, 'benefit' => ['Satu', 'Dua', 'Tiga', 'Empat', 'Lima', 'Enam']]);

        $this->get(route('layanan.detail', $l))->assertOk()
            ->assertSeeInOrder([rupiah(60_000), 'Hemat 25%', rupiah(45_000) . ' / porsi', 'Isi / Benefit Paket', 'Satu', 'Enam'])
            ->assertSee(route('pemesanan.create', ['layanan' => $l->id]), false)
            ->assertSee('Konsultasi via WhatsApp')
            ->assertSee(rawurlencode('Harga: ' . rupiah(45_000) . ' / porsi'), false);
    }

    public function test_detail_tanpa_diskon_benefit_dan_foto_tetap_aman(): void
    {
        $this->get(route('layanan.detail', $this->layanan()))->assertOk()
            ->assertSee(rupiah(45_000) . ' / porsi')
            ->assertSee('Harga tetap')
            ->assertDontSee('data-harga-normal', false)
            ->assertDontSee('data-benefit', false)
            ->assertDontSee('data-thumb="', false);
    }

    public function test_detail_meng_escape_teks_dan_menyembunyikan_layanan_nonaktif(): void
    {
        $l = $this->layanan(['nama' => 'Paket <b>X</b>', 'benefit' => ['<script>alert(1)</script>']]);

        $this->get(route('layanan.detail', $l))->assertOk()
            ->assertDontSee('<b>X</b>', false)
            ->assertDontSee('<script>alert(1)</script>', false);

        $l->update(['aktif' => false]);
        $this->get(route('layanan.detail', $l))->assertNotFound();
    }
}
