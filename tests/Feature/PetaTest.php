<?php

namespace Tests\Feature;

use App\Models\Pelanggan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Endpoint pencarian alamat untuk peta di form pemesanan (/peta/cari dan /peta/alamat). Nominatim selalu di-fake:
 * test tidak pernah menghubungi layanan sungguhan.
 */
class PetaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ikes.geocoder.aktif' => true, 'ikes.geocoder.url' => 'https://nominatim.test',
            'ikes.geocoder.user_agent' => 'IkesTest/1.0', 'ikes.geocoder.cache_jam' => 1,
        ]);
    }

    private function masuk(): static
    {
        $pel = Pelanggan::create(['nama' => 'Rina', 'email' => 'rina@ikes.test', 'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123')]);

        return $this->actingAs($pel, 'pelanggan');
    }

    public function test_tamu_diarahkan_ke_login(): void
    {
        Http::fake();

        $this->get(route('peta.cari', ['q' => 'Gedung Serbaguna']))->assertRedirect(route('pelanggan.login'));
        $this->get(route('peta.alamat', ['lat' => -6.3, 'lng' => 108.3]))->assertRedirect(route('pelanggan.login'));
        Http::assertNothingSent();
    }

    public function test_cari_mengembalikan_kandidat_ringkas_dan_membuang_yang_rusak(): void
    {
        Http::fake(['nominatim.test/search*' => Http::response([
            ['lat' => '-6.3270000', 'lon' => '108.3200000', 'display_name' => 'Gedung Serbaguna, Indramayu, Jawa Barat', 'name' => 'Gedung Serbaguna'],
            ['lat' => 'bukan-angka', 'lon' => 'x', 'display_name' => 'Rusak'],
        ])]);

        $this->masuk()->getJson(route('peta.cari', ['q' => 'Gedung Serbaguna']))->assertOk()->assertExactJson(['hasil' => [
            ['label' => 'Gedung Serbaguna, Indramayu, Jawa Barat', 'nama' => 'Gedung Serbaguna', 'lat' => -6.327, 'lng' => 108.32],
        ]]);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'nominatim.test/search')
            && $r['q'] === 'Gedung Serbaguna' && $r['countrycodes'] === 'id' && $r['format'] === 'jsonv2'
            && (int) $r['limit'] === 5 && $r->header('User-Agent')[0] === 'IkesTest/1.0');
    }

    public function test_cari_menolak_kata_kunci_terlalu_pendek(): void
    {
        Http::fake();

        $this->masuk()->getJson(route('peta.cari', ['q' => 'ab']))->assertStatus(422)->assertJsonValidationErrors('q');
        Http::assertNothingSent();
    }

    public function test_cari_yang_sama_dilayani_dari_cache(): void
    {
        Http::fake(['nominatim.test/search*' => Http::response([
            ['lat' => '-6.3', 'lon' => '108.3', 'display_name' => 'Indramayu', 'name' => 'Indramayu'],
        ])]);

        $pelanggan = $this->masuk();
        $pelanggan->getJson(route('peta.cari', ['q' => 'Indramayu']))->assertOk();
        $pelanggan->getJson(route('peta.cari', ['q' => '  indramayu ']))->assertOk()->assertJsonPath('hasil.0.label', 'Indramayu');

        Http::assertSentCount(1);   // permintaan kedua tidak menyentuh Nominatim (juga menjaga batas 1 permintaan per detik)
    }

    public function test_hasil_kosong_bukan_kegagalan(): void
    {
        Http::fake(['nominatim.test/search*' => Http::response([])]);

        $this->masuk()->getJson(route('peta.cari', ['q' => 'tempat tidak ada']))->assertOk()->assertExactJson(['hasil' => []]);
    }

    public function test_gangguan_jaringan_dijawab_dengan_pesan_aman_tanpa_detail_internal(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 7: connection refused ke nominatim.test'));

        $res = $this->masuk()->getJson(route('peta.cari', ['q' => 'Gedung Serbaguna']))->assertStatus(503);

        $this->assertStringContainsString('tidak tersedia', $res->json('pesan'));
        $this->assertStringContainsString('mengisi alamat secara manual', $res->json('pesan'));
        $this->assertStringNotContainsString('cURL', $res->getContent());
        $this->assertStringNotContainsString('nominatim', $res->getContent());
    }

    public function test_status_error_dari_nominatim_dijawab_503(): void
    {
        Http::fake(['nominatim.test/*' => Http::response('Server Error', 500)]);

        $this->masuk()->getJson(route('peta.cari', ['q' => 'Gedung Serbaguna']))->assertStatus(503)->assertJsonStructure(['pesan']);
    }

    public function test_geocoder_nonaktif_tidak_memanggil_layanan_luar(): void
    {
        config(['ikes.geocoder.aktif' => false]);
        Http::fake();

        $this->masuk()->getJson(route('peta.cari', ['q' => 'Gedung Serbaguna']))->assertStatus(503)->assertJsonStructure(['pesan']);
        Http::assertNothingSent();
    }

    public function test_alamat_dari_titik(): void
    {
        Http::fake(['nominatim.test/reverse*' => Http::response([
            'lat' => '-6.3', 'lon' => '108.3', 'display_name' => 'Jl. Mawar, Indramayu', 'name' => '',
        ])]);

        $this->masuk()->getJson(route('peta.alamat', ['lat' => -6.3, 'lng' => 108.3]))->assertOk()
            ->assertJsonPath('hasil.label', 'Jl. Mawar, Indramayu')->assertJsonPath('hasil.nama', null);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'nominatim.test/reverse') && (float) $r['lat'] === -6.3 && (float) $r['lon'] === 108.3);
    }

    public function test_titik_tanpa_alamat_menghasilkan_null(): void
    {
        Http::fake(['nominatim.test/reverse*' => Http::response(['error' => 'Unable to geocode'])]);

        $this->masuk()->getJson(route('peta.alamat', ['lat' => 0, 'lng' => 0]))->assertOk()->assertExactJson(['hasil' => null]);
    }

    public function test_alamat_menolak_koordinat_tidak_valid(): void
    {
        Http::fake();
        $pelanggan = $this->masuk();

        $pelanggan->getJson(route('peta.alamat', ['lat' => 'abc', 'lng' => 108]))->assertStatus(422)->assertJsonValidationErrors('lat');
        $pelanggan->getJson(route('peta.alamat', ['lat' => 91, 'lng' => 108]))->assertStatus(422)->assertJsonValidationErrors('lat');
        $pelanggan->getJson(route('peta.alamat', ['lat' => 10, 'lng' => 181]))->assertStatus(422)->assertJsonValidationErrors('lng');
        Http::assertNothingSent();
    }
}
