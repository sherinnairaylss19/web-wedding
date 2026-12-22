<?php

namespace App\Http\Controllers;

use App\Http\Requests\{KalkulasiPemesananRequest, StorePemesananRequest};
use App\Models\{Klien, Layanan, Pemesanan, TransaksiPembayaran};
use App\Services\{AturanPemesananService, EmailAdminService, KalkulasiHargaService, KelayakanTestimoniService, MilestonePesananService, NotifikasiService, PelepasanKedaluwarsaService, PembatalanMandiriService, PengajuanRescheduleService, VirtualAccountDinamisService, WhatsAppService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

class PemesananController extends Controller
{
    /** UC-02: form pemesanan. Rute ini di balik middleware 'pelanggan' (wajib login); tujuan ?layanan=ID dipulihkan setelah login. */
    public function create(Request $request, AturanPemesananService $aturan)
    {
        $pelanggan = $request->user('pelanggan');

        return view('client.pemesanan', [
            // Data akun mengisi nama dan nomor WhatsApp di form (tetap bisa diubah).
            'pelanggan' => $pelanggan,
            // Satu akun = satu pemesanan aktif: tampilkan peringatan lebih awal, penolakan sebenarnya tetap di store().
            'pesananAktif' => config('ikes.pemesanan.satu_pemesanan_aktif')
                ? $pelanggan->pemesanan()->aktif()->latest('id')->first(['id', 'kode'])
                : null,
            'layanan' => Layanan::aktif()->orderBy('kategori', 'desc')->orderBy('harga')->get(),
            'dipilih' => $request->integer('layanan') ?: null,
            // Jendela tanggal acara (H-30..H-90, WIB) dan tanggal yang kuotanya sudah penuh, untuk membatasi pilihan tanggal di form.
            'jendela' => $aturan->jendela(),
            'tanggalPenuh' => $aturan->tanggalPenuhDalamJendela(),
            // Kuota terpakai per tanggal (['Y-m-d' => jumlah]) untuk menampilkan sisa slot, dan lama soft-lock (jam; 0 = nonaktif) untuk banner aturan.
            'kuotaTerpakai' => $aturan->kuotaTerpakaiDalamJendela(),
            // Kapasitas khusus yang diatur admin per tanggal (['Y-m-d' => maks]; 0 = ditutup) menggantikan kapasitas bawaan pada tanggal itu.
            'kapasitasKhusus' => $aturan->kapasitasKhususDalamJendela(),
            'softLockJam' => $aturan->softLockJam(),
        ]);
    }

    public function store(StorePemesananRequest $request, AturanPemesananService $aturan, WhatsAppService $wa, MilestonePesananService $milestone, NotifikasiService $notifikasi, EmailAdminService $email, KalkulasiHargaService $kalkulasi)
    {
        // Format, jendela tanggal, layanan ganda, dan maksimal 1 paket Wedding sudah divalidasi di StorePemesananRequest.
        $d = $request->validated();
        $pelangganId = auth('pelanggan')->id();

        $p = DB::transaction(function () use ($d, $aturan, $pelangganId, $milestone, $kalkulasi) {
            // Urutan penting: mutex lebih dulu (pemesanan diproses satu per satu), baru aturan yang bergantung pada data.
            // Kuota dan "1 akun = 1 pemesanan aktif" dibaca dengan locking read, jadi dua pemesanan bersamaan tidak sama-sama lolos.
            $aturan->kunci();
            $aturan->pastikanBelumPunyaPemesananAktif($pelangganId);
            $aturan->pastikanKuotaTersedia($d['tanggal_acara']);

            // Titik peta (sudah tervalidasi berpasangan) dibulatkan ke 7 desimal, sesuai kolom decimal(10,7).
            $titik = fn (string $k) => isset($d["{$k}_lat"], $d["{$k}_lng"])
                ? [round((float) $d["{$k}_lat"], 7), round((float) $d["{$k}_lng"], 7)]
                : [null, null];
            [$alamatLat, $alamatLng] = $titik('alamat');
            [$lokasiLat, $lokasiLng] = $titik('lokasi');

            // Klien dicocokkan lewat kolom no_hp_normal (0812-xxx = +62 812 xxx; unique dan terindeks): satu query, dan
            // nomor yang sama dengan format berbeda tidak menjadi dua klien. Klien yang dihapus lunak dipulihkan.
            $klien = Klien::cariAtauBuat($d['no_hp'], $d['nama'], $d['alamat'] ?? null, $alamatLat, $alamatLng);
            // Penggabungan baris, jumlah efektif, harga, dan benefit dihitung di KalkulasiHargaService (sama dengan pratinjau).
            $baris = $kalkulasi->susun($d['items']);
            $subtotal = $kalkulasi->total($baris);
            // Kode diambil dari penghitung per tahun (kunci baris di DB), bukan dari count(): aman untuk pemesanan
            // bersamaan dan untuk pesanan yang pernah dihapus. Dipanggil di dalam transaksi ini.
            $p = Pemesanan::create([
                'kode' => Pemesanan::buatKode(),
                'klien_id' => $klien->id,
                'pelanggan_id' => $pelangganId,
                'tanggal_acara' => $d['tanggal_acara'],
                'lokasi_acara' => $d['lokasi_acara'],
                'lokasi_lat' => $lokasiLat,
                'lokasi_lng' => $lokasiLng,
                'lokasi_detail' => $d['lokasi_detail'] ?? null,
                'metode_bayar_pilihan' => $d['metode_bayar_pilihan'] ?? null,
                'total_biaya' => $subtotal,
                // Soft-lock: slot tanggal ini ditahan sampai tenggat (null bila soft-lock nonaktif). Dibayar/bukti terkirim = hard-lock.
                // Perlu penawaran: tenggat DP baru berjalan setelah admin menetapkan harga (Admin\PemesananController::ubahRincian).
                'soft_lock_sampai' => $baris->contains(fn ($b) => $b['rincian_harga']['perlu_penawaran']) ? null : $aturan->softLockSampai(),
            ]);
            foreach ($baris as $b) {
                $p->detail()->create([
                    'layanan_id' => $b['layanan']->id, 'jumlah' => $b['jumlah'],
                    'harga_satuan' => $b['harga_satuan'], 'penyesuaian' => $b['penyesuaian'], 'subtotal' => $b['subtotal'],
                    'custom_request' => $b['custom_request'],
                    'custom_benefits' => $b['custom_benefits'], 'rincian_harga' => $b['rincian_harga'],
                ]);
            }
            // Tahapan awal checklist kesiapan acara (sesuai kategori layanan), satu transaksi dengan pesanannya.
            $milestone->buatBawaan($p);
            return $p;
        });

        // Notifikasi in-app untuk admin (5E); kegagalan hanya dilaporkan, tidak menggagalkan pemesanan.
        $notifikasi->pesananBaru($p);
        $email->pesananBaru($p);

        $this->notifikasiOwner($p, $wa);

        // URL bertanda tangan: ringkasan (berisi data pribadi) tidak bisa dibuka dengan menebak kode.
        // Flash 'baru' membuat halaman ringkasan langsung membuka WhatsApp owner (hanya sekali).
        return redirect(URL::signedRoute('pemesanan.ringkasan', ['pemesanan' => $p->kode]))->with('baru', true);
    }

    /** Pratinjau harga (JSON) untuk form pemesanan. Tidak menyimpan apa pun. */
    public function kalkulasi(KalkulasiPemesananRequest $request, KalkulasiHargaService $kalkulasi)
    {
        $baris = $kalkulasi->susun($request->validated()['items']);
        $total = $kalkulasi->total($baris);

        return response()->json([
            'items' => $baris->map(fn ($b) => [
                'layanan_id' => $b['layanan']->id,
                'nama' => $b['layanan']->nama,
                'jumlah' => $b['jumlah'],
                'harga_satuan' => $b['harga_satuan'],
                'penyesuaian' => $b['penyesuaian'],
                'subtotal' => $b['subtotal'],
                'custom_benefits' => $b['custom_benefits'],
                'rincian_harga' => $b['rincian_harga'],
            ])->all(),
            'total' => $total,
            'dp' => (int) ceil($total * config('ikes.dp_persen') / 100),
            'perlu_penawaran' => $baris->contains(fn ($b) => $b['rincian_harga']['perlu_penawaran']),
        ]);
    }

    /**
     * Kirim notifikasi WA otomatis ke owner lewat Fonnte (opsional).
     * Aktif hanya bila FONNTE_TOKEN diisi; kegagalan tidak boleh menggagalkan pemesanan (WhatsAppService::kirim tidak melempar).
     */
    private function notifikasiOwner(Pemesanan $p, WhatsAppService $wa): void
    {
        if (! $wa->gatewayTersedia()) {
            return;
        }

        $p->loadMissing('klien', 'detail.layanan');
        $pesan = "*Pemesanan Baru - Ike's Gallery*\n\n"
            . "Kode: {$p->kode}\nNama: {$p->klien->nama}\nWA: {$p->klien->no_hp}\n"
            . "Layanan:\n" . $p->daftarLayananTeks() . "\nTanggal Acara: " . tgl_long($p->tanggal_acara) . "\n"
            . "Lokasi: {$p->lokasi_acara}\n"
            . ($p->lokasi_detail ? "Patokan: {$p->lokasi_detail}\n" : '')
            . ($p->petaUrl() ? "Peta Lokasi: {$p->petaUrl()}\n" : '')
            . ($p->klien->petaUrl() ? "Peta Alamat Klien: {$p->klien->petaUrl()}\n" : '')
            . ($p->metode_bayar_pilihan ? "Metode Bayar: {$p->metode_bayar_pilihan}\n" : '')
            . 'Estimasi: ' . rupiah($p->total_biaya)
            . ($p->menungguHarga() ? "\nPERLU PENAWARAN: tetapkan harga di panel admin sebelum klien bisa membayar DP." : '');

        $wa->kirim(config('ikes.wa_number'), $pesan);
    }

    /**
     * Cek Pesanan (area pelanggan, wajib login): daftar pesanan MILIK AKUN ini dan kolom cari kode.
     * Hanya pesanan dengan pelanggan_id = akun yang login yang pernah ditampilkan; pesanan akun lain dan pesanan lama
     * tanpa akun (pelanggan_id kosong) tidak ikut.
     */
    public function cek(Request $request, KelayakanTestimoniService $kelayakan)
    {
        $pelanggan = $request->user('pelanggan');

        return view('client.cek', [
            'pesanan' => $pelanggan->pemesanan()->with('detail.layanan')->orderByDesc('id')->get(),
            // Tombol "Beri Testimoni" hanya untuk pesanan yang layak (Selesai, belum punya testimoni, milik akun ini).
            'idLayakTestimoni' => $kelayakan->idPesananLayak($pelanggan),
        ]);
    }

    public function cekProses(Request $request)
    {
        $d = $request->validate(['kode' => 'required|string|max:30']);

        // Pencarian lewat relasi akun: kode yang tidak ada, milik akun lain, atau pesanan lama tanpa akun semuanya
        // tidak ditemukan dan mendapat satu pesan yang sama, sehingga keberadaan kode orang lain tidak bisa ditebak.
        $p = $request->user('pelanggan')->pemesanan()->where('kode', strtoupper(trim($d['kode'])))->first();
        if (! $p) {
            return back()->withInput()->withErrors(['kode' => 'Kode pemesanan tidak ditemukan di akun Anda. Periksa kembali kodenya.']);
        }

        return redirect()->route('pemesanan.status', $p);
    }

    /**
     * Status dan rincian satu pesanan. Hanya pemilik (pelanggan_id cocok). Pesanan akun lain, pesanan lama tanpa akun, dan
     * kode yang tidak ada semuanya mendapat 403 yang sama, jadi akun yang login tidak bisa menebak kode milik orang lain
     * lewat perbedaan 403/404. Halaman ini hanya MENAMPILKAN data; perubahan pesanan dikonsultasikan lewat WhatsApp.
     * Parameter berupa kode mentah (bukan route model binding) agar middleware login selalu berjalan lebih dulu.
     */
    public function status(Request $request, string $pemesanan, KelayakanTestimoniService $kelayakan, PengajuanRescheduleService $rescheduleService, AturanPemesananService $aturan, MilestonePesananService $milestone, PembatalanMandiriService $pembatalan, PelepasanKedaluwarsaService $pelepasan, VirtualAccountDinamisService $va)
    {
        $p = Pemesanan::with('klien', 'detail.layanan', 'pembayaran', 'reschedule', 'testimoni', 'pengembalian', 'konfirmasiPembayaran', 'pengajuanReschedule', 'diskusi')
            ->where('kode', strtoupper(trim($pemesanan)))->first();
        $pelangganId = $request->user('pelanggan')->id;
        abort_unless($p && $p->milikPelanggan($pelangganId), 403);

        // Auto-release untuk pesanan yang sedang dibuka: bila soft-lock-nya sudah lewat tanpa pembayaran, dilepas sekarang juga agar
        // status yang tampil akurat tanpa menunggu scheduler. Dilakukan setelah pengecekan kepemilikan.
        if ($pelepasan->lepasJikaKedaluwarsa($p)) {
            $p->refresh();
        }

        return view('client.status', [
            // Tenggat soft-lock (null bila pesanan tidak sedang dalam masa menunggu DP): hanya pesanan tanpa bukti/pembayaran yang masih berjalan.
            'batasSoftLock' => $p->dalamSoftLock() ? $p->soft_lock_sampai : null,
            'p' => $p,
            // Tombol "Beri Testimoni" memakai aturan kelayakan yang sama dengan form dan penyimpanan testimoni.
            'layakTestimoni' => $kelayakan->layak($p, $pelangganId),
            // Ajukan Reschedule: null = layak (form tampil); teks = alasan belum/tidak bisa (ditampilkan sebagai penjelasan).
            'alasanTidakBisaReschedule' => $rescheduleService->alasanTidakBisa($p),
            // Jendela tanggal baru (H-30..H-90, WIB) untuk membatasi kolom tanggal; server tetap memvalidasi ulang.
            'jendelaReschedule' => $aturan->jendela(),
            // Pembatalan mandiri: null = layak (form tampil); teks = alasan belum/tidak bisa (penjelasan). Dibaca SEBELUM checklist dilengkapi di bawah.
            'alasanTidakBisaBatal' => $pembatalan->alasanTidakBisa($p),
            'hMinBatal' => $pembatalan->hMin(),
            // Checklist kesiapan acara (baca-saja). Dihitung setelah pengecekan kepemilikan di atas; pesanan lama tanpa tahapan dilengkapi di sini.
            'kesiapan' => $milestone->untukTampilan($p),
            // Virtual Account otomatis: tombol hanya bila gateway aktif; VA aktif (Menunggu dan belum kedaluwarsa) ditampilkan beserta tenggatnya.
            'vaTersedia' => $va->tersedia(),
            'vaAktif' => $va->aktifUntuk($p),
            // Dana VA yang sudah masuk tetapi belum diterima otomatis (Perlu Ditinjau) atau sudah dikembalikan: pemberitahuan baca-saja.
            'vaDitinjau' => TransaksiPembayaran::where('pemesanan_id', $p->id)
                ->whereIn('status', [TransaksiPembayaran::PERLU_DITINJAU, TransaksiPembayaran::DIKEMBALIKAN])
                ->orderByDesc('id')->limit(5)->get(),
        ]);
    }

    /** UC-03: ringkasan + tombol konsultasi WhatsApp. Hanya untuk pemilik pesanan (akun yang membuatnya). */
    public function ringkasan(Pemesanan $pemesanan)
    {
        abort_unless($pemesanan->milikPelanggan(auth('pelanggan')->id()), 403);

        return view('client.ringkasan', ['p' => $pemesanan->load('klien', 'detail.layanan')]);
    }
}
