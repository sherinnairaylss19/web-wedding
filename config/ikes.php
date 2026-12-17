<?php

// Nomor WhatsApp RESMI Ike's Gallery, satu-satunya sumber untuk semua tombol WA, footer, invoice, dan notifikasi.
// Atur lewat .env IKES_WHATSAPP_ADMIN (format bebas: 0822-..., +62 822 ..., 62822...); dinormalkan otomatis ke 62...
// tanpa spasi/tanda baca. IKES_WA adalah nama lama, hanya dibaca bila IKES_WHATSAPP_ADMIN kosong.
$waAdmin = normalisasi_hp(env('IKES_WHATSAPP_ADMIN') ?: env('IKES_WA')) ?: '6282249346097';

return [
    'wa_number' => $waAdmin,
    // Opsional: token Fonnte (fonnte.com) agar owner dapat pesan WA otomatis tiap ada pemesanan baru.
    // Kosongkan untuk menonaktifkan; alur click-to-chat tetap berjalan.
    'fonnte_token' => env('FONNTE_TOKEN'),
    // Nomor untuk ditampilkan; selalu diturunkan dari nomor resmi agar teks dan tautan tidak pernah berbeda.
    'phone'     => '+62-' . preg_replace('/^(\d{3})(\d{4})(\d+)$/', '$1-$2-$3', substr($waAdmin, 2)),
    'email'     => env('IKES_EMAIL', 'ikesunaniwedding@gmail.com'),
    // Email akun admin default (login panel admin dan alamat penerima notifikasi admin). Terpisah dari 'email' di atas,
    // yaitu kontak publik usaha. Atur lewat .env: IKES_ADMIN_EMAIL.
    'admin_email' => env('IKES_ADMIN_EMAIL') ?: 'ekimaulana102@gmail.com',

    // Keamanan akun admin (temuan T-1).
    //  - password_awal: password akun admin PERTAMA yang dibuat `php artisan db:seed` (IKES_ADMIN_PASSWORD). Kosong atau kurang dari
    //    password_min karakter = seeder membuat password acak dan menampilkannya sekali di terminal. Tidak ada nilai bawaan di kode.
    //    Hapus variabel ini dari .env setelah seeding; password dapat diganti lewat panel admin (menu Ganti Password).
    //  - password_min: panjang minimal password admin (seeder dan layar ganti password).
    //  - batas: pembatas percobaan per KOMBINASI email + IP (App\Services\BatasPercobaanAdmin). login = percobaan GAGAL masuk;
    //    ganti_password = password lama yang salah. 'maks' = jumlah percobaan, 'detik' = lama jendela/penguncian.
    //    Pembatas IP kasar (throttle di routes/web.php) tetap berlaku sebagai lapisan pertama.
    'admin' => [
        'password_awal' => trim((string) env('IKES_ADMIN_PASSWORD', '')),
        'password_min' => 12,
        'batas' => [
            'login' => ['maks' => (int) env('IKES_ADMIN_LOGIN_MAKS', 5), 'detik' => (int) env('IKES_ADMIN_LOGIN_DETIK', 900)],
            'ganti_password' => ['maks' => 5, 'detik' => 900],
        ],
    ],

    // Kebijakan pembayaran. Ubah lewat .env (IKES_DP_PERSEN, IKES_PELUNASAN_HARI) tanpa menyentuh kode.
    // DP: persentase total biaya. Pembayaran yang mencapai nilai ini otomatis mengonfirmasi pesanan.
    'dp_persen' => (int) env('IKES_DP_PERSEN', 50),
    // Pelunasan paling lambat N hari sebelum tanggal acara; setelah itu pesanan ditandai jatuh tempo.
    'pelunasan_hari' => (int) env('IKES_PELUNASAN_HARI', 7),
    'address'   => env('IKES_ADDRESS', "Alamat Ike's Gallery (isi di .env)"),

    // Pusat peta awal pada form pemesanan (dipakai bila klien belum memilih titik). Sesuaikan dengan wilayah layanan
    // lewat .env: IKES_MAP_LAT, IKES_MAP_LNG, IKES_MAP_ZOOM.
    'map' => [
        'lat' => (float) env('IKES_MAP_LAT', -6.2088),
        'lng' => (float) env('IKES_MAP_LNG', 106.8456),
        'zoom' => (int) env('IKES_MAP_ZOOM', 12),
    ],

    // Pencarian alamat untuk peta di form pemesanan (Nominatim / OpenStreetMap). Dipanggil dari SERVER, bukan dari browser,
    // agar mematuhi kebijakan pemakaian Nominatim: maksimal 1 permintaan per detik untuk seluruh aplikasi, User-Agent yang
    // mengidentifikasi aplikasi, hasil di-cache, dan tanpa autocomplete. Untuk trafik tinggi, arahkan IKES_GEOCODER_URL ke
    // instance sendiri atau penyedia yang kompatibel dengan Nominatim. aktif=false mematikan pencarian; peta dan input
    // manual tetap berfungsi.
    'geocoder' => [
        'aktif' => (bool) env('IKES_GEOCODER_AKTIF', true),
        'url' => rtrim((string) env('IKES_GEOCODER_URL', 'https://nominatim.openstreetmap.org'), '/'),
        'user_agent' => env('IKES_GEOCODER_UA', 'IkesGalleryWeb/1.0 (' . env('IKES_EMAIL', 'ikesunaniwedding@gmail.com') . ')'),
        'timeout' => (int) env('IKES_GEOCODER_TIMEOUT', 4),
        'cache_jam' => (int) env('IKES_GEOCODER_CACHE_JAM', 168),
    ],

    // Aturan pemesanan (divalidasi di server, zona waktu WIB / Asia/Jakarta; lihat App\Services\AturanPemesananService).
    'pemesanan' => [
        // KAPASITAS HARIAN: maksimal pemesanan (selain yang Dibatalkan) pada satu tanggal acara. Pesanan yang menunggu pembayaran
        // (soft-lock) ikut menempati kuota sampai dibayar atau dilepas otomatis. Atur lewat .env: IKES_MAKS_PEMESANAN_PER_TANGGAL.
        'maks_per_tanggal' => (int) env('IKES_MAKS_PEMESANAN_PER_TANGGAL', 3),
        // SOFT-LOCK: lama (jam) slot tanggal dikunci sementara sejak pesanan dibuat, sebagai batas waktu pelanggan mengirim bukti
        // pembayaran DP pertama. Lewat batas tanpa bukti/pembayaran, pesanan dibatalkan otomatis (dibatalkan_oleh = 'sistem') dan
        // kuota tanggal kembali tersedia (App\Services\PelepasanKedaluwarsaService, perintah `php artisan pemesanan:lepas-kedaluwarsa`,
        // dijadwalkan tiap 5 menit). Pesanan yang sudah punya pembayaran, bukti yang menunggu/diterima, atau status Dikonfirmasi
        // (hard-lock) tidak pernah dilepas otomatis. Isi 0 untuk mematikan soft-lock. Atur lewat .env: IKES_SOFT_LOCK_JAM.
        'soft_lock_jam' => (int) env('IKES_SOFT_LOCK_JAM', 24),
        // Maksimal layanan berbeda dalam satu pemesanan.
        'maks_layanan' => (int) env('IKES_MAKS_LAYANAN', 2),
        // Jendela tanggal acara: paling cepat H-h_min, paling lambat H-h_maks dari hari ini (WIB). Di luarnya ditolak.
        'h_min' => (int) env('IKES_H_MIN', 5),
        'h_maks' => (int) env('IKES_H_MAKS', 90),
        // 1 akun pelanggan = 1 pemesanan aktif (Menunggu Konfirmasi / Dikonfirmasi) pada satu waktu.
        'satu_pemesanan_aktif' => (bool) env('IKES_SATU_PEMESANAN_AKTIF', true),
        // Pengajuan reschedule oleh pelanggan: tanggal acara saat ini harus masih paling cepat N hari lagi (WIB); lebih dekat
        // dari itu jadwal dianggap terkunci dan perubahan dibicarakan lewat WhatsApp. Bawaan mengikuti h_min. Tanggal baru
        // yang diminta harus berada di jendela H-h_min..H-h_maks, sama seperti saat memesan.
        'reschedule_h_min' => (int) env('IKES_RESCHEDULE_H_MIN', env('IKES_H_MIN', 5)),
        // Pembatalan mandiri oleh pelanggan (lihat App\Services\PembatalanMandiriService): tanggal acara harus masih paling cepat
        // N hari lagi (WIB); lebih dekat dari itu pembatalan dibicarakan dengan admin lewat WhatsApp.
        'pembatalan_h_min' => (int) env('IKES_PEMBATALAN_H_MIN', 14),
        // Jumlah tahapan checklist PERTAMA (menurut urutan) yang dianggap tahap administrasi awal, bukan persiapan: bawaannya 2
        // ("Pesanan diterima" dan "Pesanan dikonfirmasi tim"). Bila ada tahapan SESUDAH itu yang sudah selesai, persiapan dianggap
        // berjalan dan pembatalan mandiri ditolak. Isi 1 bila konfirmasi tim juga harus dihitung sebagai persiapan.
        'pembatalan_tahap_awal' => (int) env('IKES_PEMBATALAN_TAHAP_AWAL', 2),
    ],

    // Pusat notifikasi in-app dan pengingat otomatis (App\Services\NotifikasiService, PengingatSoftLockService).
    // pengingat_soft_lock_jam: pesanan menunggu DP diingatkan sekali saat tenggat soft-lock tinggal sekian jam (tidak lebih dari separuh
    // lama soft-lock; 0 = nonaktif). email_pengingat: kirim juga email bila akun pelanggan punya email, lewat driver mail aplikasi
    // (MAIL_MAILER=log di lokal menulis ke storage/logs, tanpa layanan berbayar). Perintah: php artisan pemesanan:ingatkan-soft-lock.
    'notifikasi' => [
        'pengingat_soft_lock_jam' => (int) env('IKES_PENGINGAT_SOFT_LOCK_JAM', 6),
        'email_pengingat' => (bool) env('IKES_NOTIF_EMAIL', false),
    ],

    // Nomor WhatsApp. cek_aktif=true menolak nomor yang DIPASTIKAN tidak terdaftar di WhatsApp (butuh FONNTE_TOKEN dan
    // device Fonnte tersambung). Bila gateway tidak bisa dihubungi, pemesanan tetap diterima (fail-open).
    'wa' => [
        'cek_aktif' => (bool) env('IKES_WA_CEK_AKTIF', false),
        'cache_jam' => (int) env('IKES_WA_CACHE_JAM', 24),
    ],

    // Autentikasi akun pelanggan (login, daftar, lupa/reset password, verifikasi email).
    //  - wajib_verifikasi: true = akun yang emailnya belum diverifikasi tidak bisa login / memakai area pelanggan.
    //    Akun lama otomatis dianggap terverifikasi oleh migrasi. Atur lewat .env: IKES_WAJIB_VERIFIKASI.
    //  - verifikasi_menit: masa berlaku tautan verifikasi email.
    //  - batas: pembatas percobaan per KOMBINASI email + IP (App\Services\BatasPercobaanAuth). 'maks' = jumlah percobaan,
    //    'detik' = lama jendela/penguncian. login & reset hanya menghitung percobaan GAGAL; daftar, lupa, kirim_ulang menghitung
    //    setiap permintaan (mencegah email-bombing ke alamat orang lain). Pembatas IP kasar di routes/web.php tetap berlaku.
    'auth' => [
        'wajib_verifikasi' => (bool) env('IKES_WAJIB_VERIFIKASI', true),
        'verifikasi_menit' => (int) env('IKES_VERIFIKASI_MENIT', 60),
        'batas' => [
            'login' => ['maks' => 5, 'detik' => 300],
            'daftar' => ['maks' => 5, 'detik' => 600],
            'lupa' => ['maks' => 3, 'detik' => 600],
            'reset' => ['maks' => 5, 'detik' => 600],
            'kirim_ulang' => ['maks' => 3, 'detik' => 600],
        ],
    ],

    // Rekening untuk transfer manual (dikonfirmasi lewat WhatsApp Ike's Gallery). Kosong = belum diisi di .env.
    'rekening' => [
        'bank' => env('IKES_BANK'),
        'nomor' => env('IKES_REKENING'),
        'atas_nama' => env('IKES_REKENING_NAMA'),
    ],
];
