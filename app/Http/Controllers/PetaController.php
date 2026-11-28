<?php

namespace App\Http\Controllers;

use App\Services\GeocodingGagal;
use App\Services\GeocodingService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoint JSON untuk peta di form pemesanan (hanya pelanggan login): cari lokasi dan cari alamat dari titik.
 * Dipanggil dari server agar kebijakan Nominatim terpenuhi (lihat GeocodingService). Kegagalan dijawab dengan pesan
 * yang aman ditampilkan; detail teknisnya hanya masuk log.
 */
class PetaController extends Controller
{
    /** GET /peta/cari?q=... : sampai 5 kandidat lokasi (di Indonesia). */
    public function cari(Request $request, GeocodingService $geo): JsonResponse
    {
        $d = $request->validate(['q' => 'required|string|min:3|max:150']);

        return $this->jawab(fn () => ['hasil' => $geo->cari($d['q'])]);
    }

    /** GET /peta/alamat?lat=..&lng=.. : alamat terdekat dari sebuah titik (hasil null bila tidak ada). */
    public function alamat(Request $request, GeocodingService $geo): JsonResponse
    {
        $d = $request->validate([
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
        ]);

        return $this->jawab(fn () => ['hasil' => $geo->balik((float) $d['lat'], (float) $d['lng'])]);
    }

    private function jawab(Closure $isi): JsonResponse
    {
        try {
            return response()->json($isi());
        } catch (GeocodingGagal $e) {
            return response()->json(['pesan' => $e->pesanPengguna()], $e->status);
        }
    }
}
