@extends('layouts.admin')
@section('judul', 'Notifikasi')
@section('content')
{{-- Pusat notifikasi admin (tahap 5E): pesanan baru, bukti pembayaran, pesan diskusi, pengajuan reschedule, dan pembatalan dari pelanggan.
     Daftar dan isi pesan dicetak lewat partial notifikasi._daftar dengan {{ }} (ter-escape penuh). Kotak masuk bersama semua admin. --}}
<div class="flex flex-wrap items-center justify-between gap-3 mb-5">
    <div class="flex flex-wrap gap-3">
        <a href="{{ route('admin.notifikasi.index') }}" class="tab {{ $belumSaja ? '' : 'tab-active' }}">Semua ({{ $jumlahSemua }})</a>
        <a href="{{ route('admin.notifikasi.index', ['status' => 'belum']) }}" class="tab {{ $belumSaja ? 'tab-active' : '' }}">Belum dibaca ({{ $jumlahBelumDibaca }})</a>
    </div>
    @if ($jumlahBelumDibaca > 0)
        <form method="POST" action="{{ route('admin.notifikasi.baca-semua') }}">@csrf<button class="btn btn-p btn-sm">Tandai semua dibaca</button></form>
    @endif
</div>
<p class="mb-5 text-xs text-charcoal/60 leading-relaxed">Notifikasi ini dibagi bersama semua admin: yang ditandai dibaca oleh satu admin tampil sudah dibaca untuk semua.</p>

@include('notifikasi._daftar', [
    'daftar' => $daftar, 'ruteBuka' => 'admin.notifikasi.buka', 'ruteBaca' => 'admin.notifikasi.baca',
    'kosong' => $belumSaja ? 'Tidak ada notifikasi yang belum dibaca.' : 'Belum ada notifikasi. Aktivitas pelanggan pada pesanan akan muncul di sini.',
])
@endsection
