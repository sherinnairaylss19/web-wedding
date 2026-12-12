<?php

namespace App\Providers;

use App\Services\NotifikasiService;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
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
        });
    }
}
