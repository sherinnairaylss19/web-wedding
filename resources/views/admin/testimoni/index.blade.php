@extends('layouts.admin')
@section('judul', 'Kelola Testimoni')
@section('content')
{{-- Moderasi testimoni (UC-13). Semua teks dari pelanggan (isi, nama klien, nama akun) dicetak dengan {{ }} sehingga di-escape. --}}
@php
    $aksi = [
        'Menunggu' => [['Tampil', 'Setujui', 'btn-p'], ['Disembunyikan', 'Sembunyikan', 'btn-r']],
        'Tampil' => [['Disembunyikan', 'Sembunyikan', 'btn-r']],
        'Disembunyikan' => [['Tampil', 'Tampilkan', 'btn-p']],
    ];
    $menunggu = (int) ($hitung['Menunggu'] ?? 0);
@endphp

@if ($menunggu > 0)
    <div class="mb-5 rounded-xl bg-ivory border border-gold/50 px-4 py-3 text-sm text-burgundy" role="status">
        <strong>{{ $menunggu }}</strong> testimoni menunggu peninjauan Anda.
    </div>
@endif
<p class="mb-5 text-xs text-charcoal/60 leading-relaxed">Hanya testimoni berstatus <strong>Tampil</strong> yang muncul di beranda dan halaman Testimoni publik. Testimoni baru dari pelanggan selalu masuk sebagai <strong>Menunggu</strong>.</p>

<div class="flex flex-wrap gap-3 mb-6">
    @foreach (['Semua', 'Menunggu', 'Tampil', 'Disembunyikan'] as $s)
        <a href="{{ route('admin.testimoni.index', $s === 'Semua' ? [] : ['status' => $s]) }}" class="tab {{ $aktif === $s ? 'tab-active' : '' }}">{{ $s }} ({{ $s === 'Semua' ? $hitung->sum() : ($hitung[$s] ?? 0) }})</a>
    @endforeach
</div>

<div class="grid gap-4">
    @forelse ($daftar as $t)
        {{-- Antrean "Menunggu" diberi garis emas di tepi kiri agar langsung terlihat. Memakai style inline karena .card sudah mengatur border. --}}
        <article id="testimoni-{{ $t->id }}" class="card p-5 flex flex-col sm:flex-row gap-4 sm:items-center" @if ($t->status_tampil === 'Menunggu') style="border-left: 4px solid #D4AF37" @endif>
            <span class="w-12 h-12 rounded-full bg-burgundy text-gold border-2 border-gold flex items-center justify-center font-serif font-semibold shrink-0" aria-hidden="true">{{ $t->inisial() }}</span>
            <div class="flex-1 min-w-0">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span class="font-medium text-burgundy break-words">{{ $t->namaKlien() }}</span>
                    <x-stars :n="$t->rating" />
                    <x-badge :t="$t->status_tampil" />
                </div>
                <p class="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-[11px] text-charcoal/50">
                    @if ($t->pemesanan)<span class="font-mono">{{ $t->pemesanan->kode }}</span>@endif
                    @if ($t->pemesanan?->tanggal_acara)<span>Acara {{ tgl_long($t->pemesanan->tanggal_acara) }}</span>@endif
                    <span>Dikirim {{ tgl($t->created_at) }}</span>
                    @if ($t->pelanggan)<span>Akun: {{ $t->pelanggan->nama }}</span>@else<span>Testimoni lama (tanpa akun)</span>@endif
                </p>
                <p class="text-sm text-charcoal/75 mt-2 leading-relaxed whitespace-pre-line break-words">{{ $t->isi }}</p>
                @if ($t->foto_url)<a href="{{ $t->foto_url }}" target="_blank" rel="noopener" class="inline-block mt-3" title="Buka foto bukti"><img src="{{ $t->foto_url }}" alt="Foto bukti" loading="lazy" class="h-24 rounded-lg border border-gold/40 object-cover" onerror="this.parentElement.remove()"></a>@endif
            </div>
            <div class="flex gap-2 shrink-0">
                @foreach ($aksi[$t->status_tampil] ?? [] as [$to, $label, $cls])
                    <form method="POST" action="{{ route('admin.testimoni.update', $t) }}" @if ($to === 'Disembunyikan') onsubmit="return confirm('Sembunyikan testimoni ini dari halaman publik?')" @endif>@csrf @method('PATCH')<input type="hidden" name="status_tampil" value="{{ $to }}"><button class="btn {{ $cls }} btn-sm">{{ $label }}</button></form>
                @endforeach
            </div>
        </article>
    @empty
        <div class="card p-10 text-center text-sm text-charcoal/60">
            @if ($aktif === 'Semua')Belum ada testimoni yang masuk.@else Tidak ada testimoni pada status ini.@endif
        </div>
    @endforelse
</div>
@endsection
