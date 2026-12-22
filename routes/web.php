<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\AkunController;
use App\Http\Controllers\DiskusiPesananController;
use App\Http\Controllers\KonfirmasiPembayaranController;
use App\Http\Controllers\NotifikasiController;
use App\Http\Controllers\PembatalanPemesananController;
use App\Http\Controllers\PemesananController;
use App\Http\Controllers\PengajuanRescheduleController;
use App\Http\Controllers\PetaController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\TestimoniController;
use App\Http\Controllers\VirtualAccountController;
use App\Http\Controllers\PelangganAuthController;
use App\Http\Controllers\PelangganPasswordController;
use App\Http\Controllers\PelangganVerifikasiController;
use App\Http\Middleware\PelangganAuth;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;

/* ---------- Publik (tanpa login) ---------- */
Route::get('/', [PublicController::class, 'beranda'])->name('beranda');
Route::redirect('/ikes_gallery', '/'); // link lama tetap berfungsi
Route::get('/katalog', [PublicController::class, 'katalog'])->name('katalog');
Route::get('/katalog/{layanan}', [PublicController::class, 'layanan'])->name('layanan.detail');
Route::get('/gallery', [PublicController::class, 'gallery'])->name('gallery');
Route::get('/profil', [PublicController::class, 'profil'])->name('profil');

/* ---------- Area pelanggan (wajib login guard 'pelanggan') ----------
 * Belum login -> /masuk; tujuan awal (mis. /pemesanan?layanan=3) disimpan di session 'pelanggan.intended' oleh
 * middleware PelangganAuth dan dipakai PelangganAuthController setelah masuk atau daftar. */
Route::middleware('pelanggan')->group(function () {
    Route::get('/pemesanan', [PemesananController::class, 'create'])->name('pemesanan.create');
    Route::post('/pemesanan', [PemesananController::class, 'store'])->middleware('throttle:10,1')->name('pemesanan.store');
    // Awalan 'kalkulasi' memberi penghitung sendiri: tanpa itu pratinjau harga ikut menghabiskan jatah throttle submit pemesanan.
    Route::post('/pemesanan/kalkulasi', [PemesananController::class, 'kalkulasi'])->middleware('throttle:60,1,kalkulasi')->name('pemesanan.kalkulasi');
    Route::get('/akun', [AkunController::class, 'index'])->name('akun');

    // Pencarian alamat untuk peta di form pemesanan (JSON; Nominatim dipanggil dari server, lihat GeocodingService).
    Route::get('/peta/cari', [PetaController::class, 'cari'])->middleware('throttle:20,1')->name('peta.cari');
    Route::get('/peta/alamat', [PetaController::class, 'alamat'])->middleware('throttle:30,1')->name('peta.alamat');

    // Cek Pesanan: hanya pesanan milik akun yang login (kepemilikan dicek di controller). Tanpa tautan bertanda tangan:
    // login + kepemilikan sudah cukup, dan halaman tidak kedaluwarsa. {pemesanan} sengaja bukan route model binding
    // (binding berjalan sebelum middleware ini, sehingga tamu bisa membedakan kode yang ada/tidak lewat 404 vs redirect).
    Route::get('/cek-pesanan', [PemesananController::class, 'cek'])->name('pemesanan.cek');
    Route::post('/cek-pesanan', [PemesananController::class, 'cekProses'])->middleware('throttle:10,1')->name('pemesanan.cek.proses');
    Route::get('/cek-pesanan/{pemesanan}', [PemesananController::class, 'status'])->name('pemesanan.status');

    // Kirim konfirmasi pembayaran (bukti transfer) untuk pesanan milik sendiri. Kode mentah, bukan route model binding, dengan
    // alasan yang sama seperti rute status di atas; kepemilikan dicek di StoreKonfirmasiPembayaranRequest::authorize().
    Route::post('/cek-pesanan/{pemesanan}/konfirmasi-pembayaran', [KonfirmasiPembayaranController::class, 'store'])
        ->middleware('throttle:10,1')->name('pemesanan.konfirmasi.store');

    // Terbitkan Virtual Account otomatis (gateway) untuk pesanan milik sendiri; kode mentah dengan alasan yang sama. Kepemilikan dicek di
    // StoreVirtualAccountRequest::authorize(); aturan tagihan di VirtualAccountDinamisService::buat(). Nominal tidak datang dari browser.
    Route::post('/cek-pesanan/{pemesanan}/virtual-account', [VirtualAccountController::class, 'store'])
        ->middleware('throttle:10,1')->name('pemesanan.va.store');

    // Ajukan reschedule (permintaan pindah tanggal acara) untuk pesanan milik sendiri; kode mentah dengan alasan yang sama.
    // Kepemilikan dicek di StorePengajuanRescheduleRequest::authorize(). Tanggal acara baru berubah bila admin menyetujui.
    Route::post('/cek-pesanan/{pemesanan}/ajukan-reschedule', [PengajuanRescheduleController::class, 'store'])
        ->middleware('throttle:10,1')->name('pemesanan.reschedule.store');

    // Batalkan pesanan sendiri (5C-client): hanya pemilik, H-14, tanpa reschedule menunggu, persiapan belum berjalan. Kode mentah dengan
    // alasan yang sama; kepemilikan dicek di StorePembatalanPemesananRequest::authorize(), aturan lainnya di PembatalanMandiriService.
    Route::post('/cek-pesanan/{pemesanan}/batalkan', [PembatalanPemesananController::class, 'store'])
        ->middleware('throttle:10,1')->name('pemesanan.batal.store');

    // Kotak diskusi pesanan (5D): pelanggan mengirim pesan untuk pesanan milik sendiri. Kode mentah dengan alasan yang sama;
    // kepemilikan dicek di StoreDiskusiPesananRequest::authorize() (403 untuk pesanan akun lain) dan di DiskusiPesananService.
    Route::post('/cek-pesanan/{pemesanan}/diskusi', [DiskusiPesananController::class, 'store'])
        ->middleware('throttle:20,1')->name('pemesanan.diskusi.store');

    // Pusat notifikasi pelanggan (5E): hanya notifikasi milik akun yang login (id mentah, bukan route model binding, dengan alasan yang sama
    // seperti rute status; id milik orang lain atau yang tidak ada mendapat 403 yang sama). Membuka notifikasi menandainya dibaca.
    Route::get('/notifikasi', [NotifikasiController::class, 'index'])->name('notifikasi.index');
    Route::post('/notifikasi/baca-semua', [NotifikasiController::class, 'bacaSemua'])->middleware('throttle:30,1')->name('notifikasi.baca-semua');
    Route::post('/notifikasi/{notifikasi}/baca', [NotifikasiController::class, 'baca'])->whereNumber('notifikasi')->middleware('throttle:60,1')->name('notifikasi.baca');
    Route::get('/notifikasi/{notifikasi}/buka', [NotifikasiController::class, 'buka'])->whereNumber('notifikasi')->name('notifikasi.buka');
});
// Ringkasan berisi data pribadi: tautan harus bertanda tangan (dicek lebih dulu agar tautan rusak langsung 403), lalu pemiliknya harus login.
Route::get('/pemesanan/{pemesanan}', [PemesananController::class, 'ringkasan'])->middleware(['signed', 'pelanggan'])->name('pemesanan.ringkasan');

Route::get('/testimoni', [TestimoniController::class, 'index'])->name('testimoni');
Route::post('/testimoni', [TestimoniController::class, 'store'])->middleware([PelangganAuth::class, 'throttle:10,1'])->name('testimoni.store');

/* ---------- Login & daftar pelanggan (untuk memesan dan kirim testimoni) ---------- */
Route::get('/masuk', [PelangganAuthController::class, 'showLogin'])->name('pelanggan.login');
Route::post('/masuk', [PelangganAuthController::class, 'login'])->middleware('throttle:10,1')->name('pelanggan.login.submit');
Route::get('/daftar', [PelangganAuthController::class, 'showRegister'])->name('pelanggan.register');
Route::post('/daftar', [PelangganAuthController::class, 'register'])->middleware('throttle:10,1')->name('pelanggan.register.submit');
Route::post('/keluar', [PelangganAuthController::class, 'logout'])->name('pelanggan.logout');

// Lupa & reset password pelanggan (broker 'pelanggans'). Pembatas IP di sini hanyalah lapisan kasar; pembatas utamanya per email + IP
// ada di controller (App\Services\BatasPercobaanAuth).
Route::get('/lupa-password', [PelangganPasswordController::class, 'showLupa'])->name('pelanggan.password.request');
Route::post('/lupa-password', [PelangganPasswordController::class, 'kirimLink'])->middleware('throttle:10,1')->name('pelanggan.password.email');
Route::get('/atur-ulang-password/{token}', [PelangganPasswordController::class, 'showReset'])->name('pelanggan.password.reset');
Route::post('/atur-ulang-password', [PelangganPasswordController::class, 'reset'])->middleware('throttle:10,1')->name('pelanggan.password.update');

// Verifikasi email akun baru. Tautan verifikasi bertanda tangan + berbatas waktu; dibuka tanpa login (pendaftar belum login).
Route::get('/verifikasi-email', [PelangganVerifikasiController::class, 'notice'])->name('pelanggan.verifikasi.notice');
Route::get('/verifikasi-email/{id}/{hash}', [PelangganVerifikasiController::class, 'verify'])->whereNumber('id')
    ->middleware(['signed', 'throttle:10,1'])->name('pelanggan.verifikasi.verify');
Route::post('/verifikasi-email/kirim-ulang', [PelangganVerifikasiController::class, 'kirimUlang'])->middleware('throttle:10,1')->name('pelanggan.verifikasi.resend');

// Tombol "Kirim Testimoni" mengarah ke sini: belum login -> ke /masuk, sudah login -> kembali ke /testimoni dengan form terbuka
Route::get('/testimoni/kirim', fn () => redirect()->route('testimoni')->with('buka_form', true))
    ->middleware(PelangganAuth::class)
    ->name('testimoni.kirim');

/* ---------- Admin (wajib login) ---------- */
Route::prefix('admin')->name('admin.')->group(function () {
    // Belum login -> halaman login. Sudah login -> otomatis ke dashboard (redirectUsersTo di bootstrap/app.php)
    Route::middleware('guest')->group(function () {
        Route::get('login', [Admin\AuthController::class, 'showLogin'])->name('login');
        // Lapisan 1: throttle IP kasar. Lapisan 2: batas percobaan gagal per email + IP di AuthController (BatasPercobaanAdmin).
        Route::post('login', [Admin\AuthController::class, 'login'])->name('login.attempt')->middleware('throttle:10,1');
    });

    // Sudah login -> panel admin. Belum login -> dilempar ke admin.login (redirectGuestsTo)
    // AuthenticateSession: sesi lain milik admin yang sama berakhir otomatis setelah password diganti (Auth::logoutOtherDevices).
    Route::middleware(['auth', AuthenticateSession::class])->group(function () {
        Route::post('logout', [Admin\AuthController::class, 'logout'])->name('logout');
        Route::get('/', [Admin\DashboardController::class, 'index'])->name('dashboard');

        // Ganti password admin (T-1): wajib password lama; kegagalan berulang dikunci per email + IP di PasswordController.
        Route::get('password', [Admin\PasswordController::class, 'edit'])->name('password.edit');
        Route::put('password', [Admin\PasswordController::class, 'update'])->middleware('throttle:10,1')->name('password.update');

        // Pusat notifikasi admin (5E): kotak masuk bersama (pesanan baru, bukti bayar, diskusi, reschedule, pembatalan). Hanya admin login.
        Route::get('notifikasi', [Admin\NotifikasiController::class, 'index'])->name('notifikasi.index');
        Route::post('notifikasi/baca-semua', [Admin\NotifikasiController::class, 'bacaSemua'])->middleware('throttle:30,1')->name('notifikasi.baca-semua');
        Route::post('notifikasi/{notifikasi}/baca', [Admin\NotifikasiController::class, 'baca'])->whereNumber('notifikasi')->middleware('throttle:60,1')->name('notifikasi.baca');
        Route::get('notifikasi/{notifikasi}/buka', [Admin\NotifikasiController::class, 'buka'])->whereNumber('notifikasi')->name('notifikasi.buka');

        // Kapasitas tanggal (5B-admin): keterisian kuota per tanggal + kapasitas khusus per tanggal (override kuota bawaan). Hanya admin login.
        Route::get('kapasitas', [Admin\KapasitasTanggalController::class, 'index'])->name('kapasitas.index');
        Route::post('kapasitas', [Admin\KapasitasTanggalController::class, 'store'])->name('kapasitas.store');
        Route::delete('kapasitas/{kapasitas}', [Admin\KapasitasTanggalController::class, 'destroy'])->name('kapasitas.destroy');

        Route::get('pemesanan', [Admin\PemesananController::class, 'index'])->name('pemesanan.index');
        Route::get('pemesanan/{pemesanan}', [Admin\PemesananController::class, 'show'])->name('pemesanan.show');
        Route::patch('pemesanan/{pemesanan}/status', [Admin\PemesananController::class, 'status'])->name('pemesanan.status');
        Route::post('pemesanan/{pemesanan}/pembayaran', [Admin\PemesananController::class, 'bayar'])->name('pemesanan.bayar');
        Route::put('pemesanan/{pemesanan}/pembayaran/{pembayaran}', [Admin\PemesananController::class, 'ubahPembayaran'])->name('pemesanan.pembayaran.update');
        Route::delete('pemesanan/{pemesanan}/pembayaran/{pembayaran}', [Admin\PemesananController::class, 'hapusPembayaran'])->name('pemesanan.pembayaran.destroy');
        Route::get('pembayaran/{pembayaran}/bukti', [Admin\PemesananController::class, 'bukti'])->name('pembayaran.bukti');
        // Transaksi VA otomatis (gateway): daftar dan tindak lanjut dana "Perlu Ditinjau" (terima manual, atau tandai dikembalikan).
        Route::get('transaksi-pembayaran', [Admin\TransaksiPembayaranController::class, 'index'])->name('transaksi-pembayaran.index');
        Route::post('transaksi-pembayaran/{transaksiPembayaran}/terima', [Admin\TransaksiPembayaranController::class, 'terima'])->middleware('throttle:30,1')->name('transaksi-pembayaran.terima');
        Route::post('transaksi-pembayaran/{transaksiPembayaran}/dikembalikan', [Admin\TransaksiPembayaranController::class, 'dikembalikan'])->middleware('throttle:30,1')->name('transaksi-pembayaran.dikembalikan');
        // Verifikasi konfirmasi pembayaran dari pelanggan: terima (jadi catatan pembayaran) atau tolak (dengan alasan).
        Route::post('pemesanan/{pemesanan}/konfirmasi-pembayaran/{konfirmasi}/terima', [Admin\KonfirmasiPembayaranController::class, 'terima'])->name('pemesanan.konfirmasi.terima');
        Route::post('pemesanan/{pemesanan}/konfirmasi-pembayaran/{konfirmasi}/tolak', [Admin\KonfirmasiPembayaranController::class, 'tolak'])->name('pemesanan.konfirmasi.tolak');
        Route::get('konfirmasi-pembayaran/{konfirmasi}/bukti', [Admin\KonfirmasiPembayaranController::class, 'bukti'])->name('konfirmasi.bukti');
        // Tinjau pengajuan reschedule dari pelanggan (5C-admin): setujui (tanggal acara pindah) atau tolak (dengan alasan). Pengajuan wajib milik pesanan di URL (404 bila bukan).
        Route::post('pemesanan/{pemesanan}/pengajuan-reschedule/{pengajuan}/setujui', [Admin\PengajuanRescheduleController::class, 'setujui'])->name('pemesanan.pengajuan-reschedule.setujui');
        Route::post('pemesanan/{pemesanan}/pengajuan-reschedule/{pengajuan}/tolak', [Admin\PengajuanRescheduleController::class, 'tolak'])->name('pemesanan.pengajuan-reschedule.tolak');
        Route::post('pemesanan/{pemesanan}/pengembalian', [Admin\PemesananController::class, 'pengembalian'])->name('pemesanan.pengembalian');
        Route::put('pemesanan/{pemesanan}/rincian', [Admin\PemesananController::class, 'ubahRincian'])->name('pemesanan.rincian');
        Route::post('pemesanan/{pemesanan}/reschedule', [Admin\PemesananController::class, 'reschedule'])->name('pemesanan.reschedule');
        Route::get('pemesanan/{pemesanan}/invoice', [Admin\PemesananController::class, 'invoice'])->name('pemesanan.invoice');
        Route::post('pemesanan/{pemesanan}/invoice/revisi', [Admin\PemesananController::class, 'revisiInvoice'])->name('pemesanan.invoice.revisi');

        // Checklist kesiapan acara (5F-2): buat tahapan bawaan, tambah, tandai selesai/belum, ubah catatan, hapus. Tahapan wajib milik pesanan di URL (404 bila bukan).
        Route::post('pemesanan/{pemesanan}/milestone/bawaan', [Admin\MilestonePesananController::class, 'bawaan'])->name('pemesanan.milestone.bawaan');
        Route::post('pemesanan/{pemesanan}/milestone', [Admin\MilestonePesananController::class, 'store'])->name('pemesanan.milestone.store');
        Route::patch('pemesanan/{pemesanan}/milestone/{milestone}/selesai', [Admin\MilestonePesananController::class, 'selesai'])->name('pemesanan.milestone.selesai');
        Route::patch('pemesanan/{pemesanan}/milestone/{milestone}/catatan', [Admin\MilestonePesananController::class, 'catatan'])->name('pemesanan.milestone.catatan');
        Route::delete('pemesanan/{pemesanan}/milestone/{milestone}', [Admin\MilestonePesananController::class, 'destroy'])->name('pemesanan.milestone.destroy');

        // Kotak diskusi pesanan (5D): admin membalas / menambah catatan; pelanggan pemilik pesanan ikut melihatnya.
        Route::post('pemesanan/{pemesanan}/diskusi', [Admin\DiskusiPesananController::class, 'store'])->middleware('throttle:30,1')->name('pemesanan.diskusi.store');

        Route::get('laporan', [Admin\LaporanController::class, 'index'])->name('laporan');
        Route::get('laporan/ekspor', [Admin\LaporanController::class, 'ekspor'])->name('laporan.ekspor');
        Route::get('laporan/pdf', [Admin\LaporanController::class, 'pdf'])->name('laporan.pdf');
        Route::resource('pengeluaran', Admin\PengeluaranController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::patch('galeri/{galeri}/aktif', [Admin\GaleriController::class, 'aktif'])->name('galeri.aktif');
        Route::resource('galeri', Admin\GaleriController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::patch('item-tambahan/{itemTambahan}/aktif', [Admin\ItemTambahanController::class, 'aktif'])->name('item-tambahan.aktif');
        Route::resource('item-tambahan', Admin\ItemTambahanController::class)->only(['index', 'store', 'update', 'destroy'])
            ->parameters(['item-tambahan' => 'itemTambahan']);
        Route::patch('layanan/{layanan}/aktif', [Admin\LayananController::class, 'aktif'])->name('layanan.aktif');
        Route::delete('layanan/foto/{foto}', [Admin\LayananController::class, 'hapusFoto'])->name('layanan.foto.destroy');
        Route::resource('layanan', Admin\LayananController::class)->only(['index', 'store', 'update', 'destroy']);
        Route::resource('klien', Admin\KlienController::class)->only(['index', 'update']);
        Route::get('testimoni', [Admin\TestimoniController::class, 'index'])->name('testimoni.index');
        Route::patch('testimoni/{testimoni}', [Admin\TestimoniController::class, 'update'])->name('testimoni.update');
    });
});
