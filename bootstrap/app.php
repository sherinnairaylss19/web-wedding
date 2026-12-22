<?php

use App\Http\Middleware\PelangganAuth;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Webhook gateway pembayaran: di luar grup 'web' (tanpa session, cookie, atau CSRF) dan di luar middleware pelanggan/admin.
            // Pembatas laju 'webhook-pembayaran' didefinisikan di AppServiceProvider.
            Route::middleware('throttle:webhook-pembayaran')->group(base_path('routes/webhook.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Belum login mengakses /admin/* -> ke halaman login admin
        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        // Sudah login membuka /admin/login -> langsung ke dashboard
        $middleware->redirectUsersTo(fn () => route('admin.dashboard'));

        // Alias untuk area pelanggan (guard 'pelanggan'): ->middleware('pelanggan'). Belum login diarahkan ke /masuk
        // dan tujuan awalnya disimpan agar setelah login pelanggan kembali ke sana.
        $middleware->alias(['pelanggan' => PelangganAuth::class]);

        // Webhook gateway dikirim server gateway (tanpa token CSRF, cookie, atau header Origin). Rutenya sudah di luar grup 'web', jadi
        // pengecualian ini lapisan pengaman kedua bila suatu hari rute itu dipindah ke grup 'web'. (Laravel 13: preventRequestForgery(),
        // bukan validateCsrfTokens() yang sudah deprecated.)
        $middleware->preventRequestForgery(except: ['webhook/pembayaran']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
