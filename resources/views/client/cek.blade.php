@extends('layouts.public')
@section('title', "Cek Pesanan – Ike's Gallery")
@section('eyebrow', 'Lacak Pesanan')
@section('judul', 'Cek Pesanan Saya')
@section('sub', 'Pantau status, pembayaran, dan rincian pesanan yang dibuat dengan akun Anda.')
@section('content')
<section class="max-w-3xl mx-auto px-4 sm:px-6 py-16 space-y-8">

    <form method="POST" action="{{ route('pemesanan.cek.proses') }}" class="card p-6 sm:p-8">
        @csrf
        <label class="lbl" for="kode">Cari dengan Kode Pemesanan</label>
        <div class="flex flex-col sm:flex-row gap-3">
            <input id="kode" name="kode" value="{{ old('kode') }}" class="inp font-mono uppercase flex-1 {{ $errors->has('kode') ? 'border-red-500' : '' }}" placeholder="IKG-2026-001" autocomplete="off" required>
            <button class="btn btn-p px-8 border border-gold/40">CEK STATUS</button>
        </div>
        @error('kode')<p class="text-xs text-red-600 mt-2" role="alert">{{ $message }}</p>@enderror
    </form>

    @if ($pesanan->isEmpty())
        <div class="card p-8 text-center">
            <p class="font-serif text-2xl text-burgundy mb-2">Belum ada pesanan di akun ini</p>
            <p class="text-sm text-charcoal/70 mb-6">Pesanan yang Anda buat dengan akun ini akan muncul di sini beserta statusnya.</p>
            <a href="{{ route('pemesanan.create') }}" class="btn btn-p">Buat Pemesanan Baru</a>
        </div>
    @else
        <div>
            <h2 class="font-serif text-xl text-burgundy">Pesanan Anda</h2>
            <div class="h-px bg-gradient-to-r from-gold/60 to-transparent mt-2 mb-5"></div>
            <ul class="space-y-4">
                @foreach ($pesanan as $p)
                    <li class="space-y-2">
                        <a href="{{ route('pemesanan.status', $p) }}" class="card p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3 hover:border-gold transition">
                            <div class="min-w-0">
                                <p class="font-mono font-semibold text-burgundy">{{ $p->kode }}</p>
                                <p class="text-xs text-charcoal/60 mt-0.5">{{ tgl_long($p->tanggal_acara) }} · {{ $p->detail->map(fn ($d) => $d->layanan?->nama ?? 'Layanan dihapus')->implode(', ') }}</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <x-badge :t="$p->status_pemesanan" />
                                <x-badge :t="$p->status_pembayaran" />
                                @if ($p->menungguHarga())<span class="rounded-full border border-gold bg-burgundy px-2.5 py-0.5 text-[10px] font-semibold text-gold">Menunggu harga admin</span>@endif
                                <span class="text-sm font-medium text-burgundy">{{ rupiah($p->total_biaya) }}</span>
                            </div>
                        </a>
                        {{-- Di luar tautan kartu agar tidak ada tautan di dalam tautan. Hanya untuk pesanan yang layak diberi testimoni. --}}
                        @if (in_array($p->id, $idLayakTestimoni, true))
                            <div class="text-right"><a href="{{ route('testimoni', ['kode' => $p->kode]) }}" class="btn btn-p btn-sm border border-gold/40">✍️ Beri Testimoni</a></div>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <p class="text-xs text-center text-charcoal/60">
        Hanya pesanan yang dibuat dengan akun ini yang tampil. Pesanan dibuat sebelum ada akun, atau kode tidak ditemukan?
        <a href="{{ wa_admin_url("Halo Ike's Gallery, saya ingin menanyakan pesanan saya yang tidak tampil di akun.") }}" target="_blank" rel="noopener" class="text-burgundy underline">Hubungi kami via WhatsApp</a>.
    </p>
</section>
@endsection
