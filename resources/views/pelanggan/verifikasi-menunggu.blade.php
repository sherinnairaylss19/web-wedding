@extends('layouts.public')
@section('title', "Verifikasi Email – Ike's Gallery")
@section('content')
<section class="max-w-md mx-auto px-4 sm:px-6 py-16">
    <div class="card p-6 sm:p-8">
        <div class="text-center mb-6">
            <p class="text-4xl mb-2" aria-hidden="true">✉️</p>
            <h1 class="font-serif text-2xl text-burgundy">Verifikasi Email Anda</h1>
            <p class="text-xs text-charcoal/60 mt-1">Klik tautan di email yang kami kirim, lalu login. Tautan berlaku {{ config('ikes.auth.verifikasi_menit') }} menit.</p>
        </div>

        @if (session('info'))
            <div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs px-4 py-3 mb-4">{{ session('info') }}</div>
        @endif

        <form method="POST" action="{{ route('pelanggan.verifikasi.resend') }}" class="space-y-4">
            @csrf
            <div>
                <label class="lbl" for="email">Belum menerima email? Kirim ulang ke</label>
                <input id="email" type="email" name="email" value="{{ old('email', session('verifikasi.email', auth('pelanggan')->user()?->email)) }}" required class="inp">
                @error('email')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <button class="btn btn-p w-full py-3">Kirim Ulang Tautan Verifikasi</button>
        </form>

        <p class="text-center text-sm text-charcoal/70 mt-5">Sudah verifikasi?
            <a href="{{ route('pelanggan.login') }}" class="text-burgundy font-medium hover:underline">Login</a>
        </p>
    </div>
</section>
@endsection
