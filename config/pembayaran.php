<?php

/**
 * Konfigurasi pembayaran non-tunai Ike's Gallery.
 *
 * Virtual Account (VA) di sini bersifat STATIS: satu nomor tetap per bank yang dimiliki usaha, ditampilkan sebagai
 * instruksi pembayaran di halaman status pesanan pelanggan. Tidak ada integrasi API gateway; pembayaran tetap
 * dikonfirmasi pelanggan lewat form konfirmasi dan diverifikasi admin (alur Tahap 4A tidak berubah).
 *
 * Semua nilai diisi lewat .env (lihat .env.example). Kanal yang nomornya kosong otomatis TIDAK ditampilkan, jadi aman
 * dibiarkan kosong. Untuk menambah bank, tambahkan satu entri baru di bawah dengan pola yang sama.
 * JANGAN menaruh kredensial/secret apa pun di sini: hanya nomor VA publik yang memang diberikan ke pelanggan.
 */
return [
    'virtual_account' => [
        'bca' => [
            'bank' => env('PEMBAYARAN_VA_BCA_BANK', 'BCA'),
            'nomor' => env('PEMBAYARAN_VA_BCA_NOMOR'),
            'atas_nama' => env('PEMBAYARAN_VA_BCA_NAMA', env('PEMBAYARAN_VA_ATAS_NAMA')),
            'catatan' => env('PEMBAYARAN_VA_BCA_CATATAN'),
        ],
        'bni' => [
            'bank' => env('PEMBAYARAN_VA_BNI_BANK', 'BNI'),
            'nomor' => env('PEMBAYARAN_VA_BNI_NOMOR'),
            'atas_nama' => env('PEMBAYARAN_VA_BNI_NAMA', env('PEMBAYARAN_VA_ATAS_NAMA')),
            'catatan' => env('PEMBAYARAN_VA_BNI_CATATAN'),
        ],
        'bri' => [
            'bank' => env('PEMBAYARAN_VA_BRI_BANK', 'BRI'),
            'nomor' => env('PEMBAYARAN_VA_BRI_NOMOR'),
            'atas_nama' => env('PEMBAYARAN_VA_BRI_NAMA', env('PEMBAYARAN_VA_ATAS_NAMA')),
            'catatan' => env('PEMBAYARAN_VA_BRI_CATATAN'),
        ],
        'mandiri' => [
            'bank' => env('PEMBAYARAN_VA_MANDIRI_BANK', 'Mandiri'),
            'nomor' => env('PEMBAYARAN_VA_MANDIRI_NOMOR'),
            'atas_nama' => env('PEMBAYARAN_VA_MANDIRI_NAMA', env('PEMBAYARAN_VA_ATAS_NAMA')),
            'catatan' => env('PEMBAYARAN_VA_MANDIRI_CATATAN'),
        ],
    ],

    // QRIS statis: dibaca halaman status pesanan lewat config('pembayaran.qris'). Sejajar dengan 'virtual_account', bukan di dalamnya.
    'qris' => [
        'nama_merchant' => env('PEMBAYARAN_QRIS_MERCHANT', 'Shop'),
        'nmid' => env('PEMBAYARAN_QRIS_NMID', 'ID1026557868266'),
        'gambar' => env('PEMBAYARAN_QRIS_GAMBAR', 'images/qris.jpeg'),
        'catatan' => env('PEMBAYARAN_QRIS_CATATAN', 'Scan kode QRIS menggunakan aplikasi bank atau e-wallet, lalu unggah bukti bayar.'),
    ],

    // Gateway pembayaran untuk Virtual Account DINAMIS (terpisah dari VA statis di atas). Aturan bisnis ada di App\Services\PembayaranGatewayService.
    //  - driver: off (bawaan, nonaktif) | fake (lokal/tes/demo offline, tanpa jaringan; DITOLAK di produksi) | sandbox (Midtrans, langkah berikutnya).
    //  - fake.secret: penanda tangan notifikasi FakeGateway; hanya nilai contoh lokal, bukan kredensial.
    // Kredensial gateway sungguhan nanti hanya lewat .env, JANGAN ditaruh di berkas ini.
    'gateway' => [
        'driver' => env('PEMBAYARAN_GATEWAY', 'off'),
        // Batas permintaan webhook per menit per IP (pembatas 'webhook-pembayaran'). Gateway wajar mengirim jauh di bawah ini.
        'webhook_per_menit' => (int) env('PEMBAYARAN_WEBHOOK_PER_MENIT', 120),
        'fake' => [
            'secret' => env('PEMBAYARAN_FAKE_SECRET') ?: 'fake-lokal-bukan-rahasia',   // ?: agar PEMBAYARAN_FAKE_SECRET= (kosong) tetap memakai bawaan
        ],
    ],

    // Akun pelanggan untuk demo/expo (database\seeders\DemoPembayaranSeeder). Password TIDAK di-hard-code: isi IKES_DEMO_PASSWORD (minimal 12
    // karakter) di .env, atau biarkan kosong agar seeder membuat password acak dan menampilkannya SEKALI di terminal.
    'demo' => [
        'password' => env('IKES_DEMO_PASSWORD'),
    ],
];
