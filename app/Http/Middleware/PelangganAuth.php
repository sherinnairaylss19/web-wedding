<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Area pelanggan (alias 'pelanggan'): pemesanan, akun, Cek Pesanan, kirim testimoni.
 *
 * Belum login -> ke /masuk. Tujuan awal disimpan di session 'pelanggan.intended' (dibaca PelangganAuthController
 * setelah login atau daftar), jadi klik "Pesan" pada paket tertentu kembali ke /pemesanan?layanan=ID setelah masuk.
 */
class PelangganAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::guard('pelanggan')->check()) {
            // Lapisan kedua di samping blokir saat login: sesi yang sudah ada tetapi emailnya belum terverifikasi (mis. wajib verifikasi
            // baru dinyalakan) tidak boleh memakai area pelanggan. Akun lama sudah ditandai terverifikasi oleh migrasi.
            if (config('ikes.auth.wajib_verifikasi') && ! Auth::guard('pelanggan')->user()->hasVerifiedEmail()) {
                if ($request->expectsJson()) {
                    return response()->json(['pesan' => 'Email Anda belum diverifikasi.'], 403);
                }

                return redirect()->route('pelanggan.verifikasi.notice')
                    ->with('info', 'Verifikasi email Anda terlebih dahulu untuk memakai akun.');
            }

            return $next($request);
        }

        // Permintaan fetch/AJAX (mis. pencarian alamat di peta): jawab 401 JSON. Jangan simpan tujuan awal dan jangan
        // mengalihkan ke halaman login, karena hasilnya HTML yang tidak bisa dibaca skrip dan tujuan JSON tidak berguna.
        if ($request->expectsJson()) {
            return response()->json(['pesan' => 'Sesi login Anda berakhir. Muat ulang halaman lalu login kembali.'], 401);
        }

        // GET: kembali ke URL yang sama (termasuk ?layanan=ID). Kirim form (POST) tidak bisa diulang oleh redirect,
        // jadi diarahkan ke halaman formnya.
        $tujuan = match (true) {
            $request->isMethod('get') => $request->fullUrl(),
            $request->routeIs('pemesanan.store') => route('pemesanan.create'),
            $request->routeIs('pemesanan.cek.proses') => route('pemesanan.cek'),
            // Kirim konfirmasi pembayaran tidak bisa diulang oleh redirect: kembali ke halaman status pesanannya.
            $request->routeIs('pemesanan.konfirmasi.store', 'pemesanan.reschedule.store', 'pemesanan.diskusi.store') => route('pemesanan.status', ['pemesanan' => (string) $request->route('pemesanan')]),
            $request->routeIs('testimoni.store') => route('testimoni.kirim'),
            // Tandai dibaca (POST) tidak bisa diulang oleh redirect: kembali ke daftar notifikasi.
            $request->routeIs('notifikasi.*') => route('notifikasi.index'),
            default => null,
        };
        if ($tujuan) {
            $request->session()->put('pelanggan.intended', $tujuan);
        }

        $info = match (true) {
            $request->routeIs('pemesanan.create', 'pemesanan.store') => 'Silakan login atau daftar terlebih dahulu untuk memesan.',
            $request->routeIs('pemesanan.konfirmasi.*') => 'Silakan login untuk mengirim konfirmasi pembayaran.',
            $request->routeIs('pemesanan.reschedule.*') => 'Silakan login untuk mengajukan reschedule.',
            $request->routeIs('pemesanan.diskusi.*') => 'Silakan login untuk mengirim pesan pada pesanan Anda.',
            $request->routeIs('pemesanan.*') => 'Silakan login untuk melihat pesanan Anda.',
            $request->routeIs('akun*') => 'Silakan login untuk membuka akun Anda.',
            $request->routeIs('notifikasi.*') => 'Silakan login untuk melihat notifikasi Anda.',
            default => 'Silakan login terlebih dahulu untuk mengirim testimoni.',
        };

        return redirect()->route('pelanggan.login')->with('info', $info);
    }
}
