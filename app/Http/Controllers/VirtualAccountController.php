<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreVirtualAccountRequest;
use App\Services\VirtualAccountDinamisService;
use Illuminate\Validation\ValidationException;

/**
 * Pelanggan menerbitkan Virtual Account otomatis (gateway) untuk pesanannya sendiri. Rute di balik middleware 'pelanggan'; kepemilikan
 * dicek di StoreVirtualAccountRequest::authorize(). Semua aturan tagihan (pesanan berjalan, harga final, sisa tagihan, tanpa konfirmasi
 * manual yang menunggu, batas waktu, satu VA aktif) ada di VirtualAccountDinamisService::buat(), yang mengunci baris pesanan.
 * Pembayarannya sendiri baru tercatat setelah webhook gateway lolos pemeriksaan (PembayaranGatewayService).
 */
class VirtualAccountController extends Controller
{
    public function store(StoreVirtualAccountRequest $request, VirtualAccountDinamisService $va)
    {
        $p = $request->pemesanan();

        try {
            $t = $va->buat($p, $request->validated('jenis_va'), $request->validated('bank_va'));
        } catch (ValidationException $e) {
            return redirect()->to(route('pemesanan.status', $p) . '#va-dinamis')
                ->withErrors(['va' => $e->validator->errors()->first('va') ?: 'Virtual Account belum dapat diterbitkan.'])
                ->withInput();
        }

        return redirect()->to(route('pemesanan.status', $p) . '#va-dinamis')
            ->with('ok', "Virtual Account {$t->bank} sudah siap. Bayar sesuai nominal sebelum batas waktu; pembayaran akan tercatat otomatis.");
    }
}
