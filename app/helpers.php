<?php

use Carbon\Carbon;

if (!function_exists('rupiah')) {
    function rupiah($n): string { return 'Rp ' . number_format((int) $n, 0, ',', '.'); }
}
if (!function_exists('tgl')) {
    function tgl($d): string { return $d ? Carbon::parse($d)->translatedFormat('j M Y') : '-'; }
}
if (!function_exists('tgl_long')) {
    function tgl_long($d): string { return $d ? Carbon::parse($d)->translatedFormat('l, j F Y') : '-'; }
}
if (!function_exists('peta_url')) {
    /** Tautan Google Maps untuk sebuah titik, atau null bila koordinatnya belum lengkap. */
    function peta_url($lat, $lng): ?string
    {
        if (! is_numeric($lat) || ! is_numeric($lng)) return null;
        return 'https://www.google.com/maps?q=' . number_format((float) $lat, 7, '.', '') . ',' . number_format((float) $lng, 7, '.', '');
    }
}
if (!function_exists('normalisasi_hp')) {
    /** 0812-xxx / +62 812 xxx / 0062812xxx / +62 (0)812 xxx / 812xxx -> 62812xxx, agar nomor yang sama dengan format berbeda bisa dicocokkan. */
    function normalisasi_hp($n): string
    {
        $d = preg_replace('/\D+/', '', (string) $n);
        if (str_starts_with($d, '00')) $d = substr($d, 2);          // awalan internasional 00
        if (str_starts_with($d, '620')) $d = '62' . substr($d, 3);  // +62 (0)812: nol trunk ikut tertulis
        if (str_starts_with($d, '0')) return '62' . substr($d, 1);
        if (str_starts_with($d, '8')) return '62' . $d;
        return $d;
    }
}
if (!function_exists('wa_url')) {
    /** Tautan click-to-chat ke sebuah nomor (dinormalkan ke 62...), atau null bila nomornya kosong. */
    function wa_url($nomor, ?string $pesan = null): ?string
    {
        $n = normalisasi_hp($nomor);
        if ($n === '') return null;
        return 'https://wa.me/' . $n . (filled($pesan) ? '?text=' . rawurlencode($pesan) : '');
    }
}
if (!function_exists('wa_admin_url')) {
    /** Tautan click-to-chat ke WhatsApp resmi Ike's Gallery (config ikes.wa_number). */
    function wa_admin_url(?string $pesan = null): string
    {
        return (string) wa_url(config('ikes.wa_number'), $pesan);
    }
}
