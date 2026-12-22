<?php

use App\Http\Controllers\WebhookPembayaranController;
use Illuminate\Support\Facades\Route;

/*
 * Webhook gateway pembayaran. Dimuat dari bootstrap/app.php (withRouting: then) DI LUAR grup middleware 'web', jadi tanpa session,
 * cookie, dan CSRF, serta di luar middleware 'pelanggan' dan 'auth' (admin): pemanggilnya adalah server gateway, bukan browser.
 * Satu-satunya pelindung adalah signature isi mentah (diperiksa gateway di PembayaranGatewayService::prosesWebhook) dan pembatas laju
 * 'webhook-pembayaran' (AppServiceProvider, config pembayaran.gateway.webhook_per_menit) yang dipasang pada grup ini.
 */
Route::post('/webhook/pembayaran', WebhookPembayaranController::class)->name('webhook.pembayaran');
