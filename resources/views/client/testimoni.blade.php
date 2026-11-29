@extends('layouts.public')
@section('title', "Testimoni & Rating – Ike's Gallery")
@section('eyebrow', 'Kata Mereka')
@section('judul', 'Testimonials & Reviews')
@section('sub', 'Pengalaman klien terdahulu sebagai bahan pertimbangan Anda sebelum memesan.')
@section('content')
<section class="max-w-5xl mx-auto px-4 sm:px-6 py-16">
    <div class="card p-6 sm:p-10 grid md:grid-cols-[auto,1fr,auto] gap-8 items-center">
        <div class="text-center"><p class="font-serif text-6xl text-burgundy leading-none">{{ number_format($rata, 1) }}</p><div class="flex justify-center mt-2"><x-stars :n="$rata" /></div><p class="text-xs text-charcoal/60 mt-1">{{ $tampil->count() }} ulasan</p></div>
        <div class="space-y-1.5">
            @foreach ($sebaran as $r => $c)
                <div class="flex items-center gap-3 text-xs"><span class="w-4 text-charcoal/60">{{ $r }}★</span>
                    <div class="flex-1 h-2 rounded-full bg-gray-100 overflow-hidden"><div class="h-full bg-gold" style="width: {{ $tampil->count() ? $c / $tampil->count() * 100 : 0 }}%"></div></div><span class="w-5 text-right text-charcoal/50">{{ $c }}</span></div>
            @endforeach
        </div>

         @auth('pelanggan')
    <button type="button" onclick="openModal('fm')" class="btn btn-p py-3.5 border border-gold/40">✍️ Kirim Testimoni</button>
@else
    <a href="{{ route('testimoni.kirim') }}" class="btn btn-p py-3.5 border border-gold/40 text-center">✍️ Kirim Testimoni</a>
@endauth

    </div>
</section>

{{-- Status testimoni milik akun yang login. Hanya testimoni akun ini; yang masih Menunggu / Disembunyikan tidak tampil
     di daftar publik di bawah, jadi pelanggan melihat statusnya di sini. Semua teks dicetak dengan {{ }} (di-escape). --}}
@auth('pelanggan')
@if ($testimoniSaya->isNotEmpty())
<section class="max-w-5xl mx-auto px-4 sm:px-6 pb-16" aria-labelledby="judul-testimoni-saya">
    <div class="mb-5">
        <h2 id="judul-testimoni-saya" class="font-serif text-xl text-burgundy">Testimoni Saya</h2>
        <div class="h-px bg-gradient-to-r from-gold/60 to-transparent mt-2"></div>
    </div>
    <ul class="grid gap-4">
        @foreach ($testimoniSaya as $s)
            <li class="card p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span class="font-mono text-sm font-semibold text-burgundy">{{ $s->pemesanan?->kode }}</span>
                        <x-stars :n="$s->rating" />
                    </div>
                    <x-badge :t="$s->status_tampil" />
                </div>
                <p class="mt-3 text-sm text-charcoal/80 leading-relaxed whitespace-pre-line break-words">{{ \Illuminate\Support\Str::limit($s->isi, 160) }}</p>
                <p class="mt-3 text-xs text-charcoal/60 leading-relaxed">{{ $s->keteranganPelanggan() }}</p>
            </li>
        @endforeach
    </ul>
</section>
@endif
@endauth

<section class="bg-burgundy relative overflow-hidden"><div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-16">
    @if ($tampil->isEmpty())<p class="text-white/70 text-center">Belum ada testimoni.</p>@endif
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">@foreach ($tampil as $t)<x-testi-card :t="$t" />@endforeach</div>
</div></section>

{{-- Form hanya dirender untuk pelanggan yang login (tamu diarahkan ke login oleh tombolnya). Pilihan pesanan berasal dari
     KelayakanTestimoniService::pesananLayak(); keputusan akhir tetap di TestimoniController::store(). --}}
@auth('pelanggan')
<div id="fm" class="modal {{ $errors->any() || $kodeDipilih || $kodeTidakLayak || session('buka_form') ? 'open' : '' }}"><div class="bg-white rounded-2xl w-full max-w-lg p-6 sm:p-8 relative my-8">
    <button type="button" data-close class="absolute top-4 right-5 text-2xl text-charcoal/40 hover:text-burgundy" aria-label="Tutup">×</button>
    <h3 class="font-serif text-2xl text-burgundy">Kirim Testimoni &amp; Rating</h3>
    <p class="text-xs text-charcoal/60 mt-1 mb-5">Testimoni akan tampil di halaman publik setelah disetujui admin.</p>

    @if ($kodeTidakLayak)
        <div role="status" class="mb-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs px-4 py-3">
            Pesanan yang Anda tuju belum dapat diberi testimoni. Pilih dari daftar pesanan yang tersedia{{ $pesananLayak->isEmpty() ? ' (saat ini belum ada)' : '' }}.
        </div>
    @endif

    @if ($pesananLayak->isEmpty())
        <div class="rounded-xl bg-ivory border border-gold/30 p-4 text-sm" role="status">
            <p class="font-semibold text-burgundy">Belum ada pesanan yang dapat diberi testimoni</p>
            <p class="mt-1 text-xs text-charcoal/70 leading-relaxed">Testimoni dapat dikirim setelah pesanan Anda berstatus <strong>Selesai</strong>, satu testimoni untuk satu pesanan.</p>
            <a href="{{ route('pemesanan.cek') }}" class="inline-block mt-3 text-xs text-burgundy underline">Lihat pesanan saya</a>
        </div>
        @error('kode')<p class="text-xs text-red-600 mt-3" role="alert">{{ $message }}</p>@enderror
    @else
    <form method="POST" action="{{ route('testimoni.store') }}" enctype="multipart/form-data" class="space-y-4">
        @csrf
        <div>
            <label class="lbl" for="kode">Pesanan <span class="text-red-600">*</span></label>
            <select id="kode" name="kode" class="inp font-mono @error('kode') !border-red-400 @enderror" required>
                <option value="">— Pilih pesanan —</option>
                @foreach ($pesananLayak as $p)
                    @php
                        $namaLayanan = \Illuminate\Support\Str::limit($p->detail->map(fn ($d) => $d->layanan?->nama ?? 'Layanan dihapus')->implode(', '), 50);
                    @endphp
                    <option value="{{ $p->kode }}" @selected($p->kode === $kodeDipilih)>{{ $p->kode }} · {{ tgl_long($p->tanggal_acara) }}@if ($namaLayanan !== '') · {{ $namaLayanan }}@endif</option>
                @endforeach
            </select>
            <p class="text-[11px] text-charcoal/50 mt-1">Hanya pesanan Anda yang sudah <strong>Selesai</strong> dan belum diberi testimoni yang tampil di sini.</p>
            @error('kode')<p class="text-xs text-red-600 mt-1" role="alert">{{ $message }}</p>@enderror
        </div>
        <div><label class="lbl">Rating <span class="text-red-600">*</span></label>
            <input type="hidden" name="rating" id="rating" value="{{ old('rating') }}">
            <div id="pick" class="flex gap-1">@for ($i = 1; $i <= 5; $i++)<button type="button" data-r="{{ $i }}" class="p-0.5"><svg class="w-8 h-8 text-gray-300" fill="currentColor" viewBox="0 0 20 20"><path d="M10 1.5l2.6 5.5 6 .8-4.4 4.2 1.1 6L10 15l-5.3 3 1.1-6L1.4 7.8l6-.8L10 1.5z"/></svg></button>@endfor</div>
            @error('rating')<p class="text-xs text-red-600 mt-1">Pilih rating bintang.</p>@enderror</div>
        <div><label class="lbl" for="isi">Isi Testimoni <span class="text-red-600">*</span></label><textarea id="isi" name="isi" rows="4" class="inp resize-none" placeholder="Ceritakan pengalaman Anda...">{{ old('isi') }}</textarea>@error('isi')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror</div>
        <div><label class="lbl" for="foto">Foto Bukti <span class="text-charcoal/40 font-normal">(opsional)</span></label>
            <input id="foto" name="foto" type="file" accept="image/jpeg,image/png,image/webp" class="text-xs w-full">
            <p class="text-[11px] text-charcoal/50 mt-1">Contoh: foto acara atau hasil layanan. Format JPG/PNG/WEBP, maksimal 2 MB.</p>
            <img id="fotoPrev" class="hidden mt-2 h-32 rounded-lg border border-gold/30 object-cover" alt="Pratinjau foto">
            @error('foto')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror</div>
        <button class="btn btn-p w-full py-3.5">Kirim Testimoni</button>
    </form>
    @endif
</div></div>
@endauth
@endsection
@push('scripts')
<script>
document.addEventListener('click', e => { const m = e.target.closest('.modal'); if (m && (e.target === m || e.target.closest('[data-close]'))) m.classList.remove('open'); });
const openModal = id => { const m = document.getElementById(id); if (m) m.classList.add('open'); };
// Elemen di bawah hanya ada bila form dirender (pelanggan login dan punya pesanan layak).
const inp = document.getElementById('rating'), pick = document.getElementById('pick');
if (inp && pick) {
    const stars = pick.querySelectorAll('svg');
    const paint = () => stars.forEach((s, i) => { s.classList.toggle('text-gold', i < +inp.value); s.classList.toggle('text-gray-300', i >= +inp.value); });
    pick.onclick = e => { const b = e.target.closest('[data-r]'); if (b) { inp.value = b.dataset.r; paint(); } };
    paint();
}
const foto = document.getElementById('foto'), prev = document.getElementById('fotoPrev');
if (foto && prev) {
    foto.onchange = () => { const f = foto.files[0]; if (f && f.type.startsWith('image/')) { prev.src = URL.createObjectURL(f); prev.classList.remove('hidden'); } else { prev.classList.add('hidden'); } };
}
</script>
@endpush
