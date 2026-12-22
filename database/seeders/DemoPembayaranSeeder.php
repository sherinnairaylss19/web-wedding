<?php

namespace Database\Seeders;

use App\Models\{Klien, Layanan, Pelanggan, Pembayaran, Pemesanan};
use App\Services\{AturanPemesananService, SimulasiPembayaranService};
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{DB, Hash};
use Illuminate\Support\Str;

/**
 * Data demo untuk peragaan pembayaran VA dinamis (expo, fallback offline). TIDAK dipanggil DatabaseSeeder; jalankan sendiri:
 *
 *     php artisan db:seed --class=DemoPembayaranSeeder
 *
 * Prasyarat: PEMBAYARAN_GATEWAY=fake dan APP_ENV=local (lalu php artisan config:clear). Ditolak di produksi.
 *
 * Membuat satu akun pelanggan demo (demo.expo@ikes.test) dan enam pesanan, masing-masing satu skenario. Setelah selesai, seeder
 * mencetak tabel berisi kode pesanan dan perintah `pembayaran:simulasi` yang cocok untuk tiap skenario.
 *
 *   dp                      baru, menunggu DP, soft-lock 24 jam        -> bayar DP: diterima, pesanan Dikonfirmasi
 *   salah-nominal           sama dengan dp                              -> bayar nominal lain: Perlu Ditinjau
 *   pelunasan               DP sudah dibayar, status DP/Dikonfirmasi    -> pelunasan: Lunas
 *   perlu-penawaran         ada item di luar katalog, harga belum final -> VA tidak tampil; bila dana tetap masuk: Perlu Ditinjau
 *   soft-lock-hampir-habis  tenggat DP 30 menit lagi                    -> pengingat soft-lock, lalu bayar tepat waktu
 *   soft-lock-lewat         tenggat DP sudah lewat 5 menit, VA sudah ada -> urutan pelepasan vs pembayaran menentukan hasilnya
 *
 * Aman dijalankan berulang: tiap jalan MENAMBAH satu set pesanan baru (kode baru), tidak menimpa atau menghapus data. Untuk kembali ke
 * kondisi awal gunakan dump database yang dibuat sebelum demo. Skenario soft-lock bergantung pada waktu, jadi jalankan seeder tidak
 * lama sebelum peragaan. Setiap pesanan ditandai catatan "[DEMO-PEMBAYARAN:<skenario>]" agar mudah dikenali dan dibersihkan.
 */
class DemoPembayaranSeeder extends Seeder
{
    public const EMAIL_AKUN = 'demo.expo@ikes.test';
    public const TANDA = '[DEMO-PEMBAYARAN:%s]';

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('DemoPembayaranSeeder tidak boleh dijalankan di produksi.');

            return;
        }

        $simulasi = app(SimulasiPembayaranService::class);
        if (! $simulasi->diizinkan()) {
            $this->command?->error('Seeder demo butuh PEMBAYARAN_GATEWAY=fake dan APP_ENV=local. Atur di .env, lalu jalankan php artisan config:clear.');

            return;
        }

        $aturan = app(AturanPemesananService::class);
        $akun = $this->akunDemo();
        $layanan = Layanan::firstOrCreate(
            ['nama' => 'Wedding Lengkap'],
            ['kategori' => 'Wedding', 'harga' => 35_000_000, 'deskripsi' => 'Rias, dekorasi, katering 300 porsi, MC, dan dokumentasi foto-video.'],
        );
        $softLockPenuh = $aturan->softLockSampai() ?? now()->addDay();
        $baris = [];

        // 1. DP lancar
        $p = $this->buatPesanan($akun, $layanan, 'dp', 1, 40, ['soft_lock_sampai' => $softLockPenuh]);
        $baris[] = [$p->kode, 'DP lancar (soft-lock 24 jam)', "php artisan pembayaran:simulasi {$p->kode}"];

        // 2. Salah nominal
        $p = $this->buatPesanan($akun, $layanan, 'salah-nominal', 2, 42, ['soft_lock_sampai' => $softLockPenuh]);
        $baris[] = [$p->kode, 'Salah nominal -> Perlu Ditinjau', "php artisan pembayaran:simulasi {$p->kode} --nominal=1000000"];

        // 3. Pelunasan: DP kebijakan sudah dibayar, pesanan otomatis Dikonfirmasi.
        $p = $this->buatPesanan($akun, $layanan, 'pelunasan', 3, 44);
        $p->pembayaran()->create([
            'jenis_pembayaran' => 'DP', 'metode_bayar' => 'Transfer', 'kanal' => Pembayaran::KANAL_MANUAL, 'referensi' => 'DEMO-DP',
            'nominal' => $p->dpTarget(), 'tanggal_bayar' => today()->toDateString(), 'catatan' => 'Data demo: DP sudah dibayar.',
        ]);
        $p->refreshPembayaran();
        $baris[] = [$p->kode, 'Pelunasan setelah DP', "php artisan pembayaran:simulasi {$p->kode} --jenis=Pelunasan"];

        // 4. Perlu penawaran: item di luar katalog, harga belum final, tenggat DP belum berjalan (soft_lock_sampai kosong).
        $p = $this->buatPesanan($akun, $layanan, 'perlu-penawaran', 4, 46, [], perluPenawaran: true);
        $baris[] = [$p->kode, 'Perlu penawaran (harga belum final)', "php artisan pembayaran:simulasi {$p->kode}   (VA tidak tampil di alur nyata; ini memperagakan jalur pengaman)"];

        // 5. Soft-lock hampir habis (masuk jendela pengingat).
        $p = $this->buatPesanan($akun, $layanan, 'soft-lock-hampir-habis', 5, 48, ['soft_lock_sampai' => now()->addMinutes(30)]);
        $baris[] = [$p->kode, 'Soft-lock hampir habis', "1) php artisan pemesanan:ingatkan-soft-lock   2) php artisan pembayaran:simulasi {$p->kode}"];

        // 6. Soft-lock sudah lewat, VA sudah diterbitkan dengan kedaluwarsa_pada = tenggat soft-lock.
        $p = $this->buatPesanan($akun, $layanan, 'soft-lock-lewat', 6, 50, ['soft_lock_sampai' => now()->subMinutes(5)]);
        $simulasi->tagihan($p, 'DP');
        $baris[] = [
            $p->kode, 'Soft-lock lewat: pelepasan vs pembayaran',
            "A) php artisan pemesanan:lepas-kedaluwarsa  lalu  php artisan pembayaran:simulasi {$p->kode} --dibayar-menit-lalu=10   -> pesanan sudah batal, dana Perlu Ditinjau. "
            . "B) lewati langkah pelepasan: pembayaran diterima dulu, pesanan terkunci dan tidak dilepas.",
        ];

        $this->command?->newLine();
        $this->command?->info('Data demo pembayaran dibuat. Skenario dan perintah peragaan:');
        $this->command?->table(['Kode', 'Skenario', 'Perintah'], $baris);
        $this->command?->line('Login pelanggan demo: ' . self::EMAIL_AKUN . ' (semua pesanan di atas milik akun ini; akun ini tidak bisa membuat pemesanan baru lewat form selama pesanan demo masih aktif).');
    }

    /** Akun pelanggan demo. Yang sudah ada tidak diubah (password-nya tidak dapat ditampilkan lagi). */
    private function akunDemo(): Pelanggan
    {
        $akun = Pelanggan::firstOrNew(['email' => self::EMAIL_AKUN]);
        if ($akun->exists) {
            $this->command?->line('Akun demo ' . self::EMAIL_AKUN . ' sudah ada; password tidak diubah.');

            return $akun;
        }

        $password = trim((string) config('pembayaran.demo.password'));
        $acak = false;
        if (mb_strlen($password) < 12) {
            if ($password !== '') {
                $this->command?->warn('IKES_DEMO_PASSWORD diabaikan karena kurang dari 12 karakter; memakai password acak.');
            }
            $password = Str::password(16, symbols: false);
            $acak = true;
        }

        $akun->fill(['nama' => 'Pelanggan Demo Expo', 'no_hp' => '0812-9000-0000', 'password' => Hash::make($password)])
            ->forceFill(['email_verified_at' => now()])   // tidak mass-assignable di model, sengaja
            ->save();

        $this->command?->warn('Akun demo dibuat: ' . self::EMAIL_AKUN);
        $this->command?->warn($acak
            ? "Password akun demo (hanya ditampilkan sekali, simpan sekarang): {$password}"
            : 'Password akun demo diambil dari IKES_DEMO_PASSWORD.');

        return $akun;
    }

    /**
     * Satu pesanan demo (klien, pesanan, dan satu baris layanan) pada tanggal acara $hari hari dari sekarang. Kode memakai
     * Pemesanan::buatKode() di dalam transaksi, jadi nomor urut tetap berlanjut dan tidak bentrok dengan data asli.
     *
     * @param  array<string, mixed>  $o  nilai tambahan/pengganti untuk kolom pemesanan
     */
    private function buatPesanan(Pelanggan $akun, Layanan $layanan, string $tag, int $urut, int $hari, array $o = [], bool $perluPenawaran = false): Pemesanan
    {
        $klien = Klien::cariAtauBuat(sprintf('0812-9000-%04d', $urut), 'Demo Expo ' . Str::headline($tag));

        $p = DB::transaction(fn () => Pemesanan::create(array_merge([
            'kode' => Pemesanan::buatKode(), 'klien_id' => $klien->id, 'pelanggan_id' => $akun->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays($hari)->toDateString(), 'lokasi_acara' => 'Gedung Demo Expo, Indramayu',
            'total_biaya' => (int) $layanan->harga, 'status_pemesanan' => 'Menunggu Konfirmasi', 'status_pembayaran' => 'Belum Bayar',
            'catatan' => sprintf(self::TANDA, $tag),
        ], $o)));

        $detail = [
            'layanan_id' => $layanan->id, 'jumlah' => 1, 'harga_satuan' => (int) $layanan->harga, 'subtotal' => (int) $layanan->harga,
        ];
        if ($perluPenawaran) {
            $detail += ['custom_request' => 'Tambah penampil live music akustik (di luar katalog)', 'rincian_harga' => ['perlu_penawaran' => true]];
        }
        $p->detail()->create($detail);

        return $p;
    }
}
