@extends('layouts.admin')
@section('title', 'Ganti Password')
@section('judul', 'Ganti Password')
@section('content')
{{-- Ganti password admin (temuan T-1). Password lama wajib; aturan password baru dan pesan galat ada di Admin\PasswordController
     (galat tampil di banner layout). Semua nilai memakai {{ }} (ter-escape); field password tidak pernah diisi ulang. --}}
<div class="max-w-xl">
    <div class="card overflow-hidden">
        <div class="px-6 py-4 border-b border-gold/20">
            <h2 class="font-serif text-lg text-burgundy">Ubah Password Admin</h2>
            <p class="text-xs text-charcoal/60 mt-0.5">Akun: {{ auth()->user()->email }}</p>
        </div>
        <form method="POST" action="{{ route('admin.password.update') }}" class="p-6 space-y-4" autocomplete="off">
            @csrf @method('PUT')
            <div>
                <label class="lbl" for="pw_lama">Password lama <span class="text-red-600">*</span></label>
                <input id="pw_lama" name="current_password" type="password" autocomplete="current-password" required
                       class="inp {{ $errors->has('current_password') ? '!border-red-400' : '' }}">
            </div>
            <div>
                <label class="lbl" for="pw_baru">Password baru <span class="text-red-600">*</span></label>
                <input id="pw_baru" name="password" type="password" autocomplete="new-password" minlength="{{ config('ikes.admin.password_min', 12) }}" maxlength="64" required
                       class="inp {{ $errors->has('password') ? '!border-red-400' : '' }}">
                <p class="text-[11px] text-charcoal/50 mt-1">Minimal {{ config('ikes.admin.password_min', 12) }} karakter, mengandung huruf besar, huruf kecil, dan angka. Harus berbeda dari password lama.</p>
            </div>
            <div>
                <label class="lbl" for="pw_konfirmasi">Ulangi password baru <span class="text-red-600">*</span></label>
                <input id="pw_konfirmasi" name="password_confirmation" type="password" autocomplete="new-password" required class="inp">
            </div>
            <button class="btn btn-p w-full py-3">Simpan Password Baru</button>
        </form>
    </div>
    <p class="text-xs text-charcoal/60 mt-4">Setelah password diganti, perangkat lain yang sedang masuk dengan akun ini akan keluar otomatis.</p>
</div>
@endsection
