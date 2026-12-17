@extends('emails._pelanggan-kerangka')
@section('isi')
<p style="margin:0 0 12px;">Halo {{ $nama }},</p>
<p style="margin:0 0 12px;">Terima kasih telah mendaftar di Ike's Gallery. Klik tombol di bawah untuk memverifikasi email Anda, lalu login untuk mulai memesan.</p>
<p style="margin:0 0 20px;"><a href="{{ $tautan }}" style="display:inline-block;background:#D4AF37;color:#33090F;font-weight:bold;text-decoration:none;padding:10px 22px;border-radius:999px;">Verifikasi Email</a></p>
<p style="margin:0 0 8px;font-size:12px;color:#777777;">Tautan berlaku {{ $menit }} menit. Bila sudah kedaluwarsa, minta tautan baru dari halaman verifikasi di situs kami.</p>
<p style="margin:0;font-size:12px;color:#777777;">Bukan Anda yang mendaftar? Abaikan email ini; akun tidak aktif sebelum tautan diklik.</p>
@endsection
