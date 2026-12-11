<?php

namespace Tests\Feature;

use App\Models\{Admin, Klien, Pelanggan, Pemesanan};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Semua tautan WhatsApp di sisi publik/pelanggan memakai nomor resmi (config ikes.wa_number);
 * tautan WhatsApp di sisi admin memakai nomor pelanggan yang dinormalkan ke 62...
 */
class WhatsAppResmiTest extends TestCase
{
    use RefreshDatabase;

    private const RESMI = '6281234500000';

    protected function setUp(): void
    {
        parent::setUp();
        config(['ikes.wa_number' => self::RESMI, 'ikes.fonnte_token' => null]);
    }

    private function pelanggan(): Pelanggan
    {
        return Pelanggan::create([
            'nama' => 'Rina', 'email' => 'rina@ikes.test', 'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ]);
    }

    private function pesanan(Pelanggan $pel): Pemesanan
    {
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '812-3456-7890']);

        return Pemesanan::create([
            'kode' => 'IKG-2026-001', 'klien_id' => $k->id, 'pelanggan_id' => $pel->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji',
            'total_biaya' => 10_000_000,
        ]);
    }

    /** Halaman memuat tautan WhatsApp, dan SEMUANYA menuju nomor resmi. */
    private function assertHanyaNomorResmi(string $url): void
    {
        $html = $this->get($url)->assertOk()->getContent();
        preg_match_all('#wa\.me/(\d*)#', $html, $m);

        $this->assertSame([self::RESMI], array_values(array_unique($m[1])), "Nomor WhatsApp di {$url}");
    }

    public function test_halaman_publik_memakai_nomor_resmi_dengan_pesan_pembuka(): void
    {
        foreach (['/', '/katalog', '/gallery', '/profil', '/testimoni'] as $url) {
            $this->assertHanyaNomorResmi($url);
            $this->get($url)->assertSee('https://wa.me/' . self::RESMI . '?text=' . rawurlencode("Halo Ike's Gallery"), false);
        }
    }

    public function test_halaman_pemesanan_dan_status_pesanan_memakai_nomor_resmi(): void
    {
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $this->actingAs($pel, 'pelanggan');

        foreach (['/pemesanan', '/akun', '/cek-pesanan', '/cek-pesanan/' . $p->kode, URL::signedRoute('pemesanan.ringkasan', ['pemesanan' => $p->kode])] as $url) {
            $this->assertHanyaNomorResmi($url);
        }

        foreach ([$p->waUrl(), $p->waTanyaUrl(), $p->waUbahUrl('tanggal')] as $tautan) {
            $this->assertStringStartsWith('https://wa.me/' . self::RESMI . '?text=', $tautan);
        }
    }

    public function test_tautan_whatsapp_admin_memakai_nomor_pelanggan_yang_dinormalkan(): void
    {
        $p = $this->pesanan($this->pelanggan());
        $admin = Admin::create(['nama' => 'Ike', 'email' => 'ike@ikes.test', 'password' => 'rahasia123']);

        $this->actingAs($admin, 'web')->get(route('admin.pemesanan.show', $p))->assertOk()
            ->assertSee('https://wa.me/6281234567890?text=', false);
    }

    public function test_helper_menormalkan_berbagai_format_nomor(): void
    {
        foreach (['0812-3456-7890', '+62 812 3456 7890', '62 (0)812.3456.7890', '812-3456-7890'] as $nomor) {
            $this->assertSame('https://wa.me/6281234567890', wa_url($nomor));
        }
        $this->assertSame('https://wa.me/6281234567890?text=Halo%20Kak', wa_url('081234567890', 'Halo Kak'));
        $this->assertNull(wa_url(''));
    }

    public function test_config_menormalkan_nomor_dari_env_dan_teks_telepon_mengikutinya(): void
    {
        $kunci = 'IKES_WHATSAPP_ADMIN';
        $lama = [$_SERVER[$kunci] ?? null, $_ENV[$kunci] ?? null];
        $_SERVER[$kunci] = $_ENV[$kunci] = '+62 857-1111-2222';

        try {
            $config = require config_path('ikes.php');
        } finally {
            unset($_SERVER[$kunci], $_ENV[$kunci]);
            if ($lama[0] !== null) $_SERVER[$kunci] = $lama[0];
            if ($lama[1] !== null) $_ENV[$kunci] = $lama[1];
        }

        $this->assertSame('6285711112222', $config['wa_number']);
        $this->assertSame('+62-857-1111-2222', $config['phone']);
    }
}
