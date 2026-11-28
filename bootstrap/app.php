<?php

use App\Http\Middleware\PelangganAuth;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Belum login mengakses /admin/* -> ke halaman login admin
        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        // Sudah login membuka /admin/login -> langsung ke dashboard
        $middleware->redirectUsersTo(fn () => route('admin.dashboard'));

        // Alias untuk area pelanggan (guard 'pelanggan'): ->middleware('pelanggan'). Belum login diarahkan ke /masuk
        // dan tujuan awalnya disimpan agar setelah login pelanggan kembali ke sana.
        $middleware->alias(['pelanggan' => PelangganAuth::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
