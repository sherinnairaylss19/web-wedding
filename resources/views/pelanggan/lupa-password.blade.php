@extends('layouts.public')
@section('title', "Lupa Password – Ike's Gallery")
@section('content')
<section class="max-w-md mx-auto px-4 sm:px-6 py-16">
    <div class="card p-6 sm:p-8">
        <div class="text-center mb-6">
            <h1 class="font-serif text-2xl text-burgundy">Lupa Password</h1>
            <p class="text-xs text-charcoal/60 mt-1">Masukkan email akun Anda. Bila terdaftar, kami kirim tautan untuk membuat password baru.</p>
        </div>

        <form method="POST" action="{{ route('pelanggan.password.email') }}" class="space-y-4">
            @csrf
            <div>
                <label class="lbl" for="email">Email</label>
                <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus class="inp">
                @error('email')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
            <button class="btn btn-p w-full py-3">Kirim Tautan Reset</button>
        </form>

        <p class="text-center text-sm text-charcoal/70 mt-5">Ingat password Anda?
            <a href="{{ route('pelanggan.login') }}" class="text-burgundy font-medium hover:underline">Login</a>
        </p>
    </div>
</section>
@endsection
