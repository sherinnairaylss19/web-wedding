<?php

namespace App\Providers;

use App\Services\Gateway\FakeGateway;
use App\Services\Gateway\GatewayPembayaranInterface;
use App\Models\TransaksiPembayaran;
use App\Services\NotifikasiService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Gateway pembayaran VA dinamis dipilih lewat PEMBAYARAN_GATEWAY. Dibuat saat dibutuhkan (bukan saat boot), jadi nilai off
        // tidak mengganggu bagian aplikasi lain. FakeGateway tidak pernah boleh aktif di produksi.
        $this->app->bind(GatewayPembayaranInterface::class, function ($app) {
            $driver = (string) config('pembayaran.gateway.driver', 'off');

            if ($driver === 'fake') {
                if ($app->isProduction()) {
                    throw new RuntimeException('PEMBAYARAN_GATEWAY=fake tidak diizinkan di lingkungan produksi.');
                }

                return new FakeGateway();
            }

            throw new RuntimeException("Gateway pembayaran '{$driver}' belum tersedia. Atur PEMBAYARAN_GATEWAY=fake untuk simulasi lokal.");
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Pembatas laju webhook gateway pembayaran (per IP). Batas dibaca saat permintaan datang, jadi dapat diubah lewat config tanpa menyentuh rute.
        RateLimiter::for('webhook-pembayaran', fn (Request $request) => Limit::perMinute(max(1, (int) config('pembayaran.gateway.webhook_per_menit', 120)))->by($request->ip()));

        // Lencana notifikasi belum dibaca (tahap 5E) di layout pelanggan dan layout admin. Dihitung per akun yang sedang login;
        // NotifikasiService mengembalikan 0 bila tabel belum ada, jadi layout tidak pernah rusak karenanya.
        View::composer('layouts.public', function ($view) {
            $view->with('notifBelumDibaca', auth('pelanggan')->check()
                ? app(NotifikasiService::class)->jumlahBelumDibacaPelanggan(auth('pelanggan')->id())
                : 0);
        });

        View::composer('layouts.admin', function ($view) {
            $view->with('notifBelumDibaca', auth()->check()
                ? app(NotifikasiService::class)->jumlahBelumDibacaAdmin(auth()->id())
                : 0);

            // Lencana menu "Transaksi VA": jumlah transaksi gateway yang perlu ditinjau. Tidak boleh merusak layout (mis. tabel belum dimigrasi).
            $jumlahVa = 0;
            if (auth()->check()) {
                try {
                    $jumlahVa = TransaksiPembayaran::perluDitinjau()->count();
                } catch (Throwable) {
                    $jumlahVa = 0;
                }
            }
            $view->with('jumlahVaDitinjau', $jumlahVa);
        });
    }
}
