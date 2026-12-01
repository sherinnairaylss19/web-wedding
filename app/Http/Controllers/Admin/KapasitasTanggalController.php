<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\KapasitasTanggal;
use App\Services\{AturanPemesananService, KapasitasTanggalService, PelepasanKedaluwarsaService};
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Kapasitas tanggal (tahap 5B-Admin): melihat keterisian kuota per tanggal mendatang dan mengatur kapasitas khusus per tanggal
 * (override kuota bawaan). Rute hanya ada di grup middleware 'auth' admin (routes/web.php); aturan dan penguncian ada di
 * App\Services\KapasitasTanggalService.
 */
class KapasitasTanggalController extends Controller
{
    public function index(Request $request, AturanPemesananService $aturan, KapasitasTanggalService $svc, PelepasanKedaluwarsaService $pelepasan)
    {
        // Slot soft-lock yang sudah kedaluwarsa dilepas dulu agar angka terpakai/sisa tidak menghitung pesanan yang sebenarnya sudah mati.
        $pelepasan->lepasSemua();

        // Tanggal dari tautan "Atur" (?tanggal=Y-m-d) mengisi form; nilai yang bukan tanggal valid diabaikan.
        $tanggalForm = null;
        $q = (string) $request->query('tanggal', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $q) && Carbon::hasFormat($q, 'Y-m-d') && checkdate((int) substr($q, 5, 2), (int) substr($q, 8, 2), (int) substr($q, 0, 4))) {
            $tanggalForm = $q;
        }

        return view('admin.kapasitas.index', [
            'keterisian' => $svc->daftarKeterisian(),
            'maksBawaan' => $aturan->maksPerTanggal(),
            'maksTertinggi' => KapasitasTanggalService::MAKS_TERTINGGI,
            'hariIni' => $aturan->hariIni(),
            'tanggalForm' => $tanggalForm,
            'khususForm' => $tanggalForm ? $aturan->kapasitasKhusus($tanggalForm) : null,
        ]);
    }

    public function store(Request $request, KapasitasTanggalService $svc)
    {
        $d = $request->validate([
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'maks' => ['required', 'integer', 'min:0', 'max:' . KapasitasTanggalService::MAKS_TERTINGGI],
            'catatan' => ['nullable', 'string', 'max:255'],
        ], [
            'tanggal.required' => 'Tanggal wajib diisi.',
            'tanggal.date_format' => 'Tanggal tidak valid. Pilih tanggal dari kalender.',
            'maks.required' => 'Kapasitas wajib diisi (isi 0 untuk menutup tanggal).',
            'maks.integer' => 'Kapasitas harus berupa bilangan bulat.',
            'maks.min' => 'Kapasitas tidak boleh negatif.',
            'maks.max' => 'Kapasitas maksimal ' . KapasitasTanggalService::MAKS_TERTINGGI . ' pemesanan per tanggal.',
            'catatan.max' => 'Catatan maksimal 255 karakter.',
        ]);

        $k = $svc->simpan($request->user(), $d['tanggal'], (int) $d['maks'], $d['catatan'] ?? null);

        return redirect()->route('admin.kapasitas.index')->with('ok', $k->ditutup()
            ? 'Tanggal ' . tgl_long($k->tanggal) . ' ditutup untuk pemesanan baru.'
            : 'Kapasitas tanggal ' . tgl_long($k->tanggal) . ' diatur menjadi ' . $k->maks . ' pemesanan.');
    }

    /** Kembalikan tanggal ke kapasitas bawaan (hapus pengecualian). */
    public function destroy(KapasitasTanggal $kapasitas, KapasitasTanggalService $svc)
    {
        $svc->hapus($kapasitas);

        return redirect()->route('admin.kapasitas.index')->with('ok', 'Kapasitas tanggal ' . tgl_long($kapasitas->tanggal) . ' dikembalikan ke bawaan.');
    }
}
