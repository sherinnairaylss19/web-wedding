@extends('layouts.public')
@section('title', "Notifikasi – Ike's Gallery")
@section('eyebrow', 'Pusat Notifikasi')
@section('judul', 'Notifikasi Saya')
@section('sub', 'Kabar terbaru tentang pesanan Anda: balasan tim, reschedule, pembayaran, dan pengingat penting.')
@section('content')
{{-- Pusat notifikasi pelanggan (tahap 5E). Daftar dan isi pesan dicetak lewat partial notifikasi._daftar dengan {{ }} (ter-escape penuh). --}}
<section class="max-w-3xl mx-auto px-4 sm:px-6 py-12 space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap gap-3">
            <a href="{{ route('notifikasi.index') }}" class="tab {{ $belumSaja ? '' : 'tab-active' }}">Semua ({{ $jumlahSemua }})</a>
            <a href="{{ route('notifikasi.index', ['status' => 'belum']) }}" class="tab {{ $belumSaja ? 'tab-active' : '' }}">Belum dibaca ({{ $jumlahBelumDibaca }})</a>
        </div>
        @if ($jumlahBelumDibaca > 0)
            <form method="POST" action="{{ route('notifikasi.baca-semua') }}">@csrf<button class="btn btn-p btn-sm border border-gold/40">Tandai semua dibaca</button></form>
        @endif
    </div>

    @include('notifikasi._daftar', [
        'daftar' => $daftar, 'ruteBuka' => 'notifikasi.buka', 'ruteBaca' => 'notifikasi.baca',
        'kosong' => $belumSaja ? 'Tidak ada notifikasi yang belum dibaca.' : 'Belum ada notifikasi. Kabar tentang pesanan Anda akan muncul di sini.',
    ])
</section>
@endsection
