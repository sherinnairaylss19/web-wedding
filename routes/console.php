<?php

use App\Services\PelepasanKedaluwarsaService;
use App\Services\PengingatSoftLockService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Auto-release soft-lock: batalkan pesanan belum bayar yang melewati tenggat (ikes.pemesanan.soft_lock_jam) agar kuota tanggal kembali
// tersedia. Pesanan yang sudah punya bukti/pembayaran atau berstatus Dikonfirmasi tidak pernah disentuh.
Artisan::command('pemesanan:lepas-kedaluwarsa', function (PelepasanKedaluwarsaService $pelepasan) {
    $n = $pelepasan->lepasSemua();
    $this->info($n > 0 ? "{$n} pemesanan kedaluwarsa dilepas." : 'Tidak ada pemesanan kedaluwarsa.');
})->purpose('Batalkan otomatis pemesanan belum bayar yang melewati batas soft-lock dan bebaskan kuota tanggalnya');

// Pengingat tenggat soft-lock DP (tahap 5E): notifikasi in-app (dan email opsional, IKES_NOTIF_EMAIL) sekali per pesanan dan tenggat untuk
// pesanan yang masih menunggu bukti DP dan tenggatnya tinggal sebentar (ikes.notifikasi.pengingat_soft_lock_jam). Aman dijalankan berulang.
Artisan::command('pemesanan:ingatkan-soft-lock', function (PengingatSoftLockService $pengingat) {
    $n = $pengingat->kirimSemua();
    $this->info($n > 0 ? "{$n} pengingat soft-lock dikirim." : 'Tidak ada pengingat soft-lock yang perlu dikirim.');
})->purpose('Kirim pengingat in-app (dan email opsional) untuk pesanan yang tenggat soft-lock DP-nya hampir habis');

// Butuh scheduler berjalan di server: php artisan schedule:run tiap menit (cron) atau php artisan schedule:work saat pengembangan.
Schedule::command('pemesanan:lepas-kedaluwarsa')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('pemesanan:ingatkan-soft-lock')->everyFifteenMinutes()->withoutOverlapping();
