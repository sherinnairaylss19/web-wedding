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
    'qris' => [
        'nama_merchant' => env('PEMBAYARAN_QRIS_MERCHANT', 'Shop'),
        'nmid' => env('PEMBAYARAN_QRIS_NMID', 'ID1026557868266'),
        'gambar' => env('PEMBAYARAN_QRIS_GAMBAR', 'images/qris.jpeg'),
        'catatan' => env('PEMBAYARAN_QRIS_CATATAN', 'Scan kode QRIS menggunakan aplikasi bank atau e-wallet, lalu unggah bukti bayar.'),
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
];
