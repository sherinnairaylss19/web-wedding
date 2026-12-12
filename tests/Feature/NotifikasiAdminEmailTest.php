<?php

namespace Tests\Feature;

use App\Mail\AdminPesananMail;
use App\Models\{Klien, Layanan, NotifikasiPesanan, Pelanggan, Pemesanan, PengajuanReschedule};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Pesanan baru dan pengajuan reschedule dari klien: notifikasi in-app admin + email ke admin. */
class NotifikasiAdminEmailTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'ekimaulana102@gmail.com';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ikes.admin_email' => self::ADMIN, 'ikes.fonnte_token' => null, 'ikes.wa.cek_aktif' => false,
            'ikes.pemesanan.h_min' => 30, 'ikes.pemesanan.h_maks' => 90,
            'ikes.pemesanan.reschedule_h_min' => 30, 'ikes.pemesanan.maks_per_tanggal' => 3,
        ]);
    }

    private function pelanggan(): Pelanggan
    {
        return Pelanggan::create([
            'nama' => 'Rina', 'email' => 'rina@ikes.test', 'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ]);
    }

    private function layanan(): Layanan
    {
        return Layanan::create(['nama' => 'Wedding Lengkap', 'kategori' => 'Wedding', 'deskripsi' => 'Paket uji', 'harga' => 35_000_000]);
    }

    private function hariKe(int $n): string
    {
        return now('Asia/Jakarta')->addDays($n)->toDateString();
    }

    private function kirimPemesanan(Pelanggan $pel, Layanan $l)
    {
        return $this->actingAs($pel, 'pelanggan')->post('/pemesanan', [
            'nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-7890',
            'items' => [['layanan_id' => $l->id, 'jumlah' => 1]],
            'tanggal_acara' => $this->hariKe(45),
            'lokasi_acara' => 'Gedung Serbaguna Indramayu',
        ]);
    }

    private function pesanan(Pelanggan $pel): Pemesanan
    {
        $l = $this->layanan();
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-7890']);
        $p = Pemesanan::create([
            'kode' => 'IKG-2026-001', 'klien_id' => $k->id, 'pelanggan_id' => $pel->id,
            'tanggal_acara' => $this->hariKe(45), 'lokasi_acara' => 'Gedung Uji', 'total_biaya' => $l->harga,
        ]);
        $p->detail()->create(['layanan_id' => $l->id, 'jumlah' => 1, 'harga_satuan' => $l->harga, 'subtotal' => $l->harga]);

        return $p;
    }

    private function kirimReschedule(Pelanggan $pel, Pemesanan $p)
    {
        return $this->actingAs($pel, 'pelanggan')->post(route('pemesanan.reschedule.store', $p), [
            'tanggal_baru' => $this->hariKe(60),
            'alasan' => 'Keluarga besar baru dapat hadir pada tanggal tersebut.',
        ]);
    }

    private function assertNotifikasiAdmin(Pemesanan $p, string $jenis, string $anchor = ''): void
    {
        $n = NotifikasiPesanan::where('tipe_penerima', NotifikasiPesanan::TIPE_ADMIN)->where('jenis', $jenis)->sole();

        $this->assertSame($p->id, (int) $n->pemesanan_id);
        $this->assertSame(route('admin.pemesanan.show', ['pemesanan' => $p->kode], false) . $anchor, $n->url);
    }

    public function test_pemesanan_baru_membuat_notifikasi_in_app_dan_email_admin(): void
    {
        Mail::fake();

        $this->kirimPemesanan($this->pelanggan(), $this->layanan())->assertSessionHasNoErrors();

        $p = Pemesanan::sole();
        $this->assertNotifikasiAdmin($p, NotifikasiPesanan::JENIS_PESANAN_BARU);

        Mail::assertSent(AdminPesananMail::class, 1);
        Mail::assertSent(AdminPesananMail::class, function (AdminPesananMail $m) use ($p) {
            $m->assertHasSubject("Pesanan baru {$p->kode} – Ike's Gallery");
            $m->assertSeeInHtml($p->kode);
            $m->assertSeeInHtml('Ayu Pratiwi');
            $m->assertSeeInHtml('0812-3456-7890');
            $m->assertSeeInHtml('Wedding Lengkap');
            $m->assertSeeInHtml(tgl_long($p->tanggal_acara));
            $m->assertSeeInHtml(route('admin.pemesanan.show', ['pemesanan' => $p->kode]), false);

            return $m->hasTo(self::ADMIN);
        });
    }

    public function test_pengajuan_reschedule_membuat_notifikasi_in_app_dan_email_admin(): void
    {
        Mail::fake();
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);

        $this->kirimReschedule($pel, $p)->assertSessionHasNoErrors();

        $r = PengajuanReschedule::sole();
        $this->assertNotifikasiAdmin($p, NotifikasiPesanan::JENIS_RESCHEDULE, '#pengajuan-reschedule');

        Mail::assertSent(AdminPesananMail::class, 1);
        Mail::assertSent(AdminPesananMail::class, function (AdminPesananMail $m) use ($p, $r) {
            $m->assertHasSubject("Pengajuan reschedule {$p->kode} – Ike's Gallery");
            $m->assertSeeInHtml($p->kode);
            $m->assertSeeInHtml('Ayu Pratiwi');
            $m->assertSeeInHtml('Wedding Lengkap');
            $m->assertSeeInHtml(tgl_long($r->tanggal_lama));
            $m->assertSeeInHtml(tgl_long($r->tanggal_baru));
            $m->assertSeeInHtml($r->alasan);
            $m->assertSeeInHtml(route('admin.pemesanan.show', ['pemesanan' => $p->kode]), false);

            return $m->hasTo(self::ADMIN);
        });
    }

    public function test_reschedule_yang_ditolak_tidak_mengirim_email(): void
    {
        Mail::fake();
        $pel = $this->pelanggan();
        $p = $this->pesanan($pel);
        $p->update(['status_pemesanan' => 'Selesai']);

        $this->kirimReschedule($pel, $p)->assertSessionHasErrors('reschedule');

        Mail::assertNothingSent();
    }

    public function test_kegagalan_smtp_tidak_menggagalkan_pemesanan(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('SMTP putus'));

        $this->kirimPemesanan($this->pelanggan(), $this->layanan())->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseCount('pemesanan', 1);
        $this->assertNotifikasiAdmin(Pemesanan::sole(), NotifikasiPesanan::JENIS_PESANAN_BARU);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_kegagalan_smtp_tidak_menggagalkan_reschedule(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('SMTP putus'));
        $pel = $this->pelanggan();

        $this->kirimReschedule($pel, $this->pesanan($pel))->assertSessionHasNoErrors()->assertSessionHas('ok');

        $this->assertDatabaseCount('pengajuan_reschedule', 1);
        Log::shouldHaveReceived('error')->once();
    }
}
