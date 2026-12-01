<?php

use App\Services\PelepasanKedaluwarsaService;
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

// Butuh scheduler berjalan di server: php artisan schedule:run tiap menit (cron) atau php artisan schedule:work saat pengembangan.
Schedule::command('pemesanan:lepas-kedaluwarsa')->everyFiveMinutes()->withoutOverlapping();
