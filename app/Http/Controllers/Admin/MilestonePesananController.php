<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{MilestonePesanan, Pemesanan};
use App\Services\{MilestonePesananService, NotifikasiService};
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tahap 5F-2: admin mengelola checklist kesiapan acara (milestone_pesanan) dari halaman detail pesanan.
 *
 * Semua rute berada di balik middleware 'auth' (guard admin): tamu dan akun pelanggan dialihkan ke login admin.
 * Aturan yang berlaku untuk setiap aksi:
 *  - Tahapan harus milik pesanan di URL; bila tidak, 404 (dicek sebelum validasi, jadi tidak membocorkan apa pun).
 *  - Perubahan berjalan dalam transaksi dengan baris pesanan dikunci (lockForUpdate), sama seperti pola di PemesananController,
 *    sehingga dua admin yang bekerja bersamaan tidak membuat urutan ganda atau menimpa satu sama lain.
 *  - Pesanan Dibatalkan tidak bisa diubah tahapannya (tahapan yang tersisa tampil "Dihentikan" bagi pelanggan).
 *  - Hanya kolom yang dikenal yang ditulis (tidak pernah $request->all()); urutan selalu dirapikan menjadi 1..n.
 *
 * Nama field form sengaja berawalan "tahap" agar tidak bentrok dengan field lain di halaman detail pesanan (mis. 'catatan'
 * milik form pembayaran) pada old() maupun galat validasi.
 */
class MilestonePesananController extends Controller
{
    /** Batas jumlah tahapan per pesanan: mencegah daftar membengkak karena salah input berulang. */
    public const MAKS_TAHAPAN = 50;

    /** Lengkapi tahapan bawaan (sesuai kategori layanan) untuk pesanan yang belum punya satu pun, mis. pesanan lama. */
    public function bawaan(Pemesanan $pemesanan, MilestonePesananService $layanan): RedirectResponse
    {
        $dibuat = DB::transaction(function () use ($pemesanan, $layanan) {
            $p = $this->kunci($pemesanan);
            $this->pastikanBisaDiubah($p);

            $dibuat = $layanan->buatBawaan($p);
            if ($dibuat === 0) {
                throw ValidationException::withMessages(['milestone' => 'Pesanan ini sudah memiliki tahapan, jadi tahapan bawaan tidak dibuat lagi. Tambah, ubah, atau hapus tahapan lewat checklist.']);
            }

            return $dibuat;
        });

        return $this->kembali($pemesanan, $dibuat . ' tahapan bawaan dibuat. Sesuaikan dengan kebutuhan acara bila perlu (tambah, ubah catatan, atau hapus).');
    }

    /** Tambah tahapan baru. Tanpa posisi: di urutan paling akhir. Dengan posisi: disisipkan di sana dan sisanya bergeser. */
    public function store(Request $request, Pemesanan $pemesanan): RedirectResponse
    {
        $d = $request->validate([
            'judul_tahap' => ['required', 'string', 'max:150'],
            'catatan_tahap_baru' => ['nullable', 'string', 'max:500'],
            'urutan_tahap' => ['nullable', 'integer', 'min:1', 'max:999'],
        ], [
            'judul_tahap.required' => 'Judul tahapan wajib diisi.',
            'judul_tahap.string' => 'Judul tahapan harus berupa teks.',
            'judul_tahap.max' => 'Judul tahapan maksimal 150 karakter.',
            'catatan_tahap_baru.string' => 'Catatan harus berupa teks.',
            'catatan_tahap_baru.max' => 'Catatan maksimal 500 karakter.',
            'urutan_tahap.integer' => 'Posisi tahapan harus berupa angka bulat.',
            'urutan_tahap.min' => 'Posisi tahapan minimal 1.',
            'urutan_tahap.max' => 'Posisi tahapan maksimal 999.',
        ]);

        DB::transaction(function () use ($pemesanan, $d) {
            $p = $this->kunci($pemesanan);
            $this->pastikanBisaDiubah($p);

            $ids = $p->milestone()->pluck('id')->all();   // sudah berurutan (urutan, id)
            if (count($ids) >= self::MAKS_TAHAPAN) {
                throw ValidationException::withMessages(['milestone' => 'Satu pesanan maksimal memiliki ' . self::MAKS_TAHAPAN . ' tahapan. Hapus tahapan yang tidak perlu sebelum menambah yang baru.']);
            }

            // Posisi di luar jangkauan dipangkas ke "paling akhir"; daftar lalu dinomori ulang 1..n agar tidak ada celah atau urutan kembar.
            $posisi = isset($d['urutan_tahap']) ? min((int) $d['urutan_tahap'], count($ids) + 1) : count($ids) + 1;

            $baru = $p->milestone()->create([
                'judul' => trim($d['judul_tahap']),
                'catatan' => filled($d['catatan_tahap_baru'] ?? null) ? trim($d['catatan_tahap_baru']) : null,
                'urutan' => $posisi,
                'selesai' => false,
                'selesai_pada' => null,
            ]);

            array_splice($ids, $posisi - 1, 0, [$baru->id]);
            $this->susunUrutan($ids);
        });

        return $this->kembali($pemesanan, 'Tahapan baru ditambahkan ke checklist.');
    }

    /**
     * Tandai selesai / belum. Form mengirim nilai tujuan (1 atau 0), bukan "balikkan", jadi klik ganda tidak membalik keadaan.
     * selesai_pada diisi saat ditandai selesai dan dikosongkan saat dibatalkan; menandai ulang tahapan yang sudah selesai
     * tidak menimpa waktu selesai yang pertama.
     */
    public function selesai(Request $request, Pemesanan $pemesanan, MilestonePesanan $milestone, NotifikasiService $notifikasi): RedirectResponse
    {
        $this->pastikanMilik($pemesanan, $milestone);

        $request->validate(['selesai' => ['required', 'boolean']], [
            'selesai.required' => 'Status tahapan wajib dikirim.',
            'selesai.boolean' => 'Status tahapan tidak valid.',
        ]);
        $selesai = $request->boolean('selesai');

        $m = DB::transaction(function () use ($pemesanan, $milestone, $selesai) {
            $p = $this->kunci($pemesanan);
            $this->pastikanBisaDiubah($p);

            $m = $p->milestone()->whereKey($milestone->id)->lockForUpdate()->first() ?? abort(404);
            if ($m->selesai !== $selesai) {
                $m->update(['selesai' => $selesai, 'selesai_pada' => $selesai ? now() : null]);
            }

            return $m;
        });

        // Notifikasi in-app untuk pelanggan (5E) hanya saat tahapan baru saja ditandai selesai (klik ganda atau membatalkan centang tidak
        // mengirim apa pun); kegagalan hanya dilaporkan.
        if ($selesai && $m->wasChanged('selesai')) {
            $notifikasi->milestoneDiperbarui($pemesanan, $m, 'selesai');
        }

        return $this->kembali($pemesanan, 'Tahapan "' . $m->judul . '" ' . ($selesai ? 'ditandai selesai.' : 'dikembalikan menjadi belum selesai.'));
    }

    /** Ubah catatan singkat tahapan (yang dibaca pelanggan). Kosong = hapus catatan. Field wajib dikirim agar tidak terhapus tanpa sengaja. */
    public function catatan(Request $request, Pemesanan $pemesanan, MilestonePesanan $milestone, NotifikasiService $notifikasi): RedirectResponse
    {
        $this->pastikanMilik($pemesanan, $milestone);

        $d = $request->validate(['catatan_tahap' => ['present', 'nullable', 'string', 'max:500']], [
            'catatan_tahap.present' => 'Catatan tahapan wajib dikirim (boleh dikosongkan).',
            'catatan_tahap.string' => 'Catatan harus berupa teks.',
            'catatan_tahap.max' => 'Catatan maksimal 500 karakter.',
        ]);

        $m = DB::transaction(function () use ($pemesanan, $milestone, $d) {
            $p = $this->kunci($pemesanan);
            $this->pastikanBisaDiubah($p);

            $m = $p->milestone()->whereKey($milestone->id)->lockForUpdate()->first() ?? abort(404);
            $m->update(['catatan' => filled($d['catatan_tahap']) ? trim($d['catatan_tahap']) : null]);

            return $m;
        });

        // Notifikasi in-app untuk pelanggan (5E) hanya bila catatan berubah dan tidak dikosongkan; kegagalan hanya dilaporkan.
        if ($m->wasChanged('catatan') && filled($m->catatan)) {
            $notifikasi->milestoneDiperbarui($pemesanan, $m, 'catatan');
        }

        return $this->kembali($pemesanan, 'Catatan tahapan "' . $m->judul . '" diperbarui.');
    }

    /** Hapus satu tahapan (permanen), lalu rapikan urutan sisanya menjadi 1..n. */
    public function destroy(Pemesanan $pemesanan, MilestonePesanan $milestone): RedirectResponse
    {
        $this->pastikanMilik($pemesanan, $milestone);

        $judul = DB::transaction(function () use ($pemesanan, $milestone) {
            $p = $this->kunci($pemesanan);
            $this->pastikanBisaDiubah($p);

            $m = $p->milestone()->whereKey($milestone->id)->lockForUpdate()->first() ?? abort(404);
            $judul = $m->judul;
            $m->delete();
            $this->susunUrutan($p->milestone()->pluck('id')->all());

            return $judul;
        });

        return $this->kembali($pemesanan, 'Tahapan "' . $judul . '" dihapus dari checklist.');
    }

    /* ---------- Pembantu ---------- */

    /** Tahapan harus milik pesanan di URL (404 bila tidak): mencegah mengubah tahapan pesanan lain lewat URL yang dimanipulasi. */
    private function pastikanMilik(Pemesanan $pemesanan, MilestonePesanan $milestone): void
    {
        abort_unless((int) $milestone->pemesanan_id === (int) $pemesanan->id, 404);
    }

    /** Kunci baris pesanan sampai transaksi selesai (WAJIB dipanggil di dalam DB::transaction). */
    private function kunci(Pemesanan $pemesanan): Pemesanan
    {
        return Pemesanan::whereKey($pemesanan->id)->lockForUpdate()->firstOrFail();
    }

    /** Pesanan Dibatalkan tidak lagi punya persiapan yang dipantau, jadi checklist-nya dibekukan. */
    private function pastikanBisaDiubah(Pemesanan $p): void
    {
        if ($p->status_pemesanan === 'Dibatalkan') {
            throw ValidationException::withMessages(['milestone' => 'Pesanan ini sudah dibatalkan sehingga checklist-nya tidak dapat diubah. Ubah status pemesanan lebih dulu bila perlu koreksi.']);
        }
    }

    /** Nomori ulang tahapan sesuai urutan id yang diberikan (1..n); hanya baris yang nomornya berubah yang ditulis. */
    private function susunUrutan(array $ids): void
    {
        foreach (array_values($ids) as $i => $id) {
            MilestonePesanan::whereKey($id)->where('urutan', '!=', $i + 1)->update(['urutan' => $i + 1]);
        }
    }

    /** Kembali ke kartu checklist di halaman detail pesanan dengan pesan sukses. */
    private function kembali(Pemesanan $pemesanan, string $pesan): RedirectResponse
    {
        return redirect(route('admin.pemesanan.show', $pemesanan) . '#checklist-kesiapan')->with('ok', $pesan);
    }
}
