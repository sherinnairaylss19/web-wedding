<?php

namespace App\Http\Controllers;

use App\Services\Gateway\GatewayPembayaranInterface;
use App\Services\PembayaranGatewayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Titik masuk notifikasi (webhook) gateway pembayaran: POST /webhook/pembayaran.
 *
 * Controller sengaja tipis. Isi MENTAH permintaan ($request->getContent(), bukan input yang sudah diurai) dan seluruh header diteruskan
 * ke PembayaranGatewayService::prosesWebhook(), yang memverifikasi signature lewat gateway terpilih (hash_equals), mencatat isi mentah dan
 * hasilnya ke webhook_log, lalu menerapkan aturan bisnis secara idempoten.
 *
 * Jawaban: 401 untuk signature palsu, 400 untuk isi yang tidak dapat dipahami, 200 untuk selebihnya (termasuk duplikat, transaksi tidak
 * dikenal, dan dana yang ditandai Perlu Ditinjau) agar gateway tidak mengulang tanpa henti, 503 bila gateway nonaktif. Galat tak
 * terduga menjadi 5xx sehingga gateway mengulang. Isi jawaban hanya kode hasil, tanpa rincian internal.
 */
class WebhookPembayaranController extends Controller
{
    public function __invoke(Request $request, PembayaranGatewayService $layanan): JsonResponse
    {
        try {
            $gateway = app(GatewayPembayaranInterface::class);
        } catch (RuntimeException) {
            // PEMBAYARAN_GATEWAY=off (atau driver belum tersedia): tidak ada yang dapat memverifikasi notifikasi, jadi tidak ada yang dicatat.
            return response()->json(['status' => 'nonaktif'], 503);
        }

        $hasil = $layanan->prosesWebhook($gateway, $request->getContent(), $request->headers->all());

        return response()->json(['status' => $hasil->kode], $hasil->httpStatus());
    }
}
