@extends('emails._pelanggan-kerangka')
@section('isi')
<p style="margin:0 0 12px;">Halo {{ $nama }},</p>
<p style="margin:0 0 12px;">Seseorang baru saja mencoba mendaftar di Ike's Gallery memakai alamat email ini, padahal email ini sudah memiliki akun.</p>
@if ($terverifikasi)
    <p style="margin:0 0 12px;">Bila itu Anda, silakan login. Lupa password? Anda bisa mengaturnya ulang.</p>
    <p style="margin:0 0 20px;">
        <a href="{{ $urlLogin }}" style="display:inline-block;background:#D4AF37;color:#33090F;font-weight:bold;text-decoration:none;padding:10px 22px;border-radius:999px;">Login</a>
        &nbsp;<a href="{{ $urlLupa }}" style="color:#800020;">Lupa password</a>
    </p>
@else
    <p style="margin:0 0 12px;">Akun ini belum diverifikasi. Bila itu Anda, minta tautan verifikasi baru lewat halaman berikut.</p>
    <p style="margin:0 0 20px;"><a href="{{ $urlVerifikasi }}" style="display:inline-block;background:#D4AF37;color:#33090F;font-weight:bold;text-decoration:none;padding:10px 22px;border-radius:999px;">Kirim Ulang Verifikasi</a></p>
@endif
<p style="margin:0;font-size:12px;color:#777777;">Bukan Anda? Abaikan email ini; tidak ada perubahan pada akun Anda.</p>
@endsection
