@extends('emails._pelanggan-kerangka')
@section('isi')
<p style="margin:0 0 12px;">Halo {{ $nama }},</p>
<p style="margin:0 0 12px;">Kami menerima permintaan untuk mengatur ulang password akun Ike's Gallery Anda. Klik tombol di bawah untuk membuat password baru.</p>
<p style="margin:0 0 20px;"><a href="{{ $tautan }}" style="display:inline-block;background:#D4AF37;color:#33090F;font-weight:bold;text-decoration:none;padding:10px 22px;border-radius:999px;">Atur Ulang Password</a></p>
<p style="margin:0 0 8px;font-size:12px;color:#777777;">Tautan berlaku {{ $menit }} menit dan hanya bisa dipakai sekali.</p>
<p style="margin:0;font-size:12px;color:#777777;">Tidak meminta reset? Abaikan email ini; password Anda tidak berubah.</p>
@endsection
