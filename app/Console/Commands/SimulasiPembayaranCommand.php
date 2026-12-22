<?php

namespace App\Console\Commands;

use App\Models\Pemesanan;
use App\Services\Gateway\NotifikasiGateway;
use App\Services\SimulasiPembayaranService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Simulasi pembayaran VA dinamis tanpa internet (demo/expo, fallback offline). Lihat App\Services\SimulasiPembayaranService:
 * hanya jalan dengan PEMBAYARAN_GATEWAY=fake dan APP_ENV=local, dan notifikasinya masuk lewat jalur webhook yang sama dengan gateway sungguhan.
 *
 * Contoh:
 *   php artisan pembayaran:simulasi IKG-2026-001                       DP dibayar lunas (VA diterbitkan bila belum ada)
 *   php artisan pembayaran:simulasi IKG-2026-001 --jenis=Pelunasan      pelunasan
 *   php artisan pembayaran:simulasi IKG-2026-001 --nominal=1000000      salah nominal  -> Perlu Ditinjau
 *   php artisan pembayaran:simulasi IKG-2026-001 --status=kedaluwarsa   VA kedaluwarsa tanpa pembayaran
 *   php artisan pembayaran:simulasi IKG-2026-001 --ulang                notifikasi dikirim dua kali -> tidak ada pembayaran ganda
 *   php artisan pembayaran:simulasi IKG-2026-001 --signature-salah      ditolak (401), tidak ada yang berubah
 */
class SimulasiPembayaranCommand extends Command
{
    protected $signature = 'pembayaran:simulasi
        {kode : Kode pesanan, mis. IKG-2026-001}
        {--jenis=DP : DP atau Pelunasan}
        {--status=berhasil : berhasil, menunggu, kedaluwarsa, atau dibatalkan}
        {--nominal= : Nominal yang "dibayar" (bawaan: sama dengan tagihan); isi nilai lain untuk memperagakan salah nominal}
        {--dibayar-menit-lalu=0 : Waktu bayar = sekian menit yang lalu (memperagakan batas kedaluwarsa VA dan soft-lock)}
        {--bank=BCA : Bank VA}
        {--baru : Batalkan tagihan VA yang masih menunggu dan terbitkan yang baru}
        {--ulang : Kirim notifikasi yang sama sekali lagi (memperagakan idempotensi)}
        {--signature-salah : Kirim dengan tanda tangan palsu (memperagakan penolakan)}';

    protected $description = 'Simulasikan pembayaran VA dinamis (FakeGateway) tanpa internet; hanya untuk demo/lokal';

    public function handle(SimulasiPembayaranService $simulasi): int
    {
        try {
            $simulasi->pastikanDiizinkan();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $jenis = match (Str::lower(trim((string) $this->option('jenis')))) {
            'dp' => 'DP',
            'pelunasan', 'lunas' => 'Pelunasan',
            default => null,
        };
        if ($jenis === null) {
            $this->error("Opsi --jenis harus 'DP' atau 'Pelunasan'.");

            return self::FAILURE;
        }

        $status = Str::lower(trim((string) $this->option('status')));
        if (! in_array($status, NotifikasiGateway::STATUS, true)) {
            $this->error('Opsi --status harus salah satu dari: ' . implode(', ', NotifikasiGateway::STATUS) . '.');

            return self::FAILURE;
        }

        $nominal = null;
        $mentah = $this->option('nominal');
        if ($mentah !== null && $mentah !== '') {
            if (! ctype_digit((string) $mentah)) {
                $this->error('Opsi --nominal harus berupa bilangan bulat rupiah tanpa titik atau koma, mis. --nominal=5000000.');

                return self::FAILURE;
            }
            $nominal = (int) $mentah;
        }

        $menit = (string) $this->option('dibayar-menit-lalu');
        if (! ctype_digit($menit)) {
            $this->error('Opsi --dibayar-menit-lalu harus berupa bilangan bulat tidak negatif.');

            return self::FAILURE;
        }

        $kode = strtoupper(trim((string) $this->argument('kode')));
        $pesanan = Pemesanan::where('kode', $kode)->first();
        if (! $pesanan) {
            $this->error("Pesanan {$kode} tidak ditemukan.");

            return self::FAILURE;
        }

        try {
            $r = $simulasi->simulasikan(
                $pesanan, $jenis, $status, $nominal, (int) $menit, (string) $this->option('bank'),
                (bool) $this->option('baru'), (bool) $this->option('ulang'), (bool) $this->option('signature-salah'),
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->tampilkan($r, $status);

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $r hasil SimulasiPembayaranService::simulasikan() */
    private function tampilkan(array $r, string $status): void
    {
        $t = $r['transaksi'];
        $p = $r['pesanan'];

        $this->newLine();
        $this->line("Pesanan {$p->kode}: {$p->klien?->nama}");
        foreach ($r['peringatan'] as $teks) {
            $this->warn('PERINGATAN: ' . $teks);
        }

        $this->info($r['dibuat'] ? 'VA baru diterbitkan oleh FakeGateway:' : 'Memakai VA yang sudah ada:');
        $this->table(['Order', 'Jenis', 'Bank', 'Nomor VA', 'Nominal ditagih', 'Kedaluwarsa'], [[
            $t->order_id, $t->jenis, $t->bank, $t->nomor_va, rupiah($t->nominal),
            $t->kedaluwarsa_pada->copy()->timezone('Asia/Jakarta')->format('d-m-Y H:i') . ' WIB',
        ]]);

        foreach ($r['hasil'] as $i => $h) {
            $this->line(sprintf('Notifikasi %d (%s): %s%s', $i + 1, $status, $h->kode, $h->catatan ? ' - ' . $h->catatan : ''));
        }

        $this->newLine();
        $this->line('Status VA sekarang: ' . $t->status . ($t->catatan_tinjau ? " ({$t->catatan_tinjau})" : ''));
        $this->line(sprintf(
            'Status pesanan sekarang: %s, pembayaran %s, terbayar %s, sisa %s.',
            $p->status_pemesanan, $p->status_pembayaran, rupiah($p->terbayar()), rupiah($p->sisa()),
        ));
        if ($t->status === \App\Models\TransaksiPembayaran::PERLU_DITINJAU) {
            $this->warn('Dana ditandai Perlu Ditinjau: belum tercatat sebagai pembayaran dan menunggu keputusan admin.');
        }
    }
}
