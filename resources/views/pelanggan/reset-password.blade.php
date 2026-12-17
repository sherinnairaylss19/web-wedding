@extends('layouts.public')
@section('title', "Atur Ulang Password – Ike's Gallery")
@section('content')
<section class="max-w-md mx-auto px-4 sm:px-6 py-16">
    <div class="card p-6 sm:p-8">
        <div class="text-center mb-6">
            <h1 class="font-serif text-2xl text-burgundy">Atur Ulang Password</h1>
            <p class="text-xs text-charcoal/60 mt-1">Buat password baru untuk akun Anda (minimal 8 karakter).</p>
        </div>

        <form method="POST" action="{{ route('pelanggan.password.update') }}" class="space-y-4">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <div>
                <label class="lbl" for="email">Email</label>
                <input id="email" type="email" name="email" value="{{ old('email', $email) }}" required class="inp" autocomplete="username">
                @error('email')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                @error('token')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="lbl" for="password">Password Baru</label>
                <input id="password" type="password" name="password" required autofocus class="inp" placeholder="Minimal 8 karakter" autocomplete="new-password">
                @error('password')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="lbl" for="password_confirmation">Ulangi Password Baru</label>
                <input id="password_confirmation" type="password" name="password_confirmation" required class="inp" autocomplete="new-password">
            </div>
            <button class="btn btn-p w-full py-3">Simpan Password Baru</button>
        </form>

        <p class="text-center text-sm text-charcoal/70 mt-5">Tautan tidak berfungsi?
            <a href="{{ route('pelanggan.password.request') }}" class="text-burgundy font-medium hover:underline">Minta tautan baru</a>
        </p>
    </div>
</section>
@endsection
