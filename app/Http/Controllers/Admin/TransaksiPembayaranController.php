<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TransaksiPembayaran;
use App\Services\TinjauTransaksiPembayaranService;
use Illuminate\Http\Request;

/**
 * Layar admin "Transaksi VA": daftar transaksi Virtual Account otomatis dan tindak lanjut dana berstatus "Perlu Ditinjau" sebelum
 * ditutup: terima manual (jadi pembayaran) atau tandai dikembalikan. Aturannya ada di TinjauTransaksiPembayaranService; controller
 * hanya memvalidasi isian dan menampilkan hasilnya. Semua rute di balik middleware 'auth' admin.
 */
class TransaksiPembayaranController extends Controller
{
    private const SEMUA = 'semua';

    public function index(Request $request, TinjauTransaksiPembayaranService $tinjau)
    {
        // Bawaan: antrean yang perlu ditinjau. 'semua' menampilkan seluruh transaksi; nilai lain yang tidak dikenal kembali ke bawaan.
        $status = (string) $request->query('status', TransaksiPembayaran::PERLU_DITINJAU);
        if ($status !== self::SEMUA && ! in_array($status, TransaksiPembayaran::STATUS, true)) {
            $status = TransaksiPembayaran::PERLU_DITINJAU;
        }

        $q = TransaksiPembayaran::with('pemesanan.klien', 'peninjau')->latest('id');
        if ($status !== self::SEMUA) {
            $q->where('status', $status);
        }
        if ($cari = trim((string) $request->query('q'))) {
            $q->where(fn ($w) => $w->where('order_id', 'like', "%{$cari}%")->orWhere('nomor_va', 'like', "%{$cari}%")
                ->orWhereHas('pemesanan', fn ($p) => $p->where('kode', 'like', "%{$cari}%")
                    ->orWhereHas('klien', fn ($k) => $k->where('nama', 'like', "%{$cari}%"))));
        }
        $daftar = $q->paginate(15)->withQueryString();

        // Per transaksi yang masih perlu ditinjau: alasan dana belum bisa dicatat sebagai pembayaran (null = bisa). Penentu sebenarnya tetap
        // service di dalam transaksi berkunci; ini hanya agar tombol dan penjelasannya jujur.
        $alasanTidakBisaTerima = [];
        foreach ($daftar as $t) {
            if ($t->status === TransaksiPembayaran::PERLU_DITINJAU && $t->pemesanan) {
                $alasanTidakBisaTerima[$t->id] = $tinjau->alasanTidakBisaDiterima($t, $t->pemesanan);
            }
        }

        return view('admin.transaksi-pembayaran.index', [
            'daftar' => $daftar,
            'status' => $status,
            'cari' => $cari ?? '',
            'jumlah' => TransaksiPembayaran::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all(),
            'alasanTidakBisaTerima' => $alasanTidakBisaTerima,
        ]);
    }

    /** Catat dana yang tertahan sebagai pembayaran (kanal VA Dinamis, dicatat atas nama admin pemutus). */
    public function terima(Request $request, TransaksiPembayaran $transaksiPembayaran, TinjauTransaksiPembayaranService $tinjau)
    {
        $d = $request->validate(['catatan' => 'nullable|string|max:255'], ['catatan.max' => 'Catatan maksimal 255 karakter.']);

        $t = $tinjau->terimaManual($transaksiPembayaran, $request->user(), $d['catatan'] ?? null);

        return redirect()->route('admin.transaksi-pembayaran.index')
            ->with('ok', 'Dana ' . rupiah((int) $t->nominal) . " (order {$t->order_id}) dicatat sebagai pembayaran.");
    }

    /** Catat bahwa dana sudah dikembalikan ke pelanggan di luar aplikasi (tanggal dan referensi wajib). */
    public function dikembalikan(Request $request, TransaksiPembayaran $transaksiPembayaran, TinjauTransaksiPembayaranService $tinjau)
    {
        $hariIni = now('Asia/Jakarta')->toDateString();
        $d = $request->validate([
            'tanggal_dikembalikan' => ['required', 'date_format:Y-m-d', "before_or_equal:{$hariIni}"],
            'catatan' => ['required', 'string', 'min:5', 'max:255'],
        ], [
            'tanggal_dikembalikan.required' => 'Tanggal pengembalian wajib diisi.',
            'tanggal_dikembalikan.date_format' => 'Format tanggal pengembalian tidak valid.',
            'tanggal_dikembalikan.before_or_equal' => 'Tanggal pengembalian tidak boleh di masa depan.',
            'catatan.required' => 'Catatan pengembalian wajib diisi (mis. bank, nomor referensi, atau nama penerima).',
            'catatan.min' => 'Catatan pengembalian minimal 5 karakter.',
            'catatan.max' => 'Catatan pengembalian maksimal 255 karakter.',
        ]);

        $t = $tinjau->tandaiDikembalikan($transaksiPembayaran, $request->user(), $d['tanggal_dikembalikan'], $d['catatan']);

        return redirect()->route('admin.transaksi-pembayaran.index')
            ->with('ok', 'Dana ' . rupiah((int) $t->nominal) . " (order {$t->order_id}) ditandai sudah dikembalikan.");
    }
}
