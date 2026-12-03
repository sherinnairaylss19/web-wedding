@extends('layouts.public')
@section('title', $layanan->nama . " – Ike's Gallery")
@section('content')
@inject('wa', 'App\Services\WhatsAppService')
@php
    $foto = $layanan->semua_foto;
    $jumlah = count($foto);
    $fleksibel = $layanan->harga_mulai_dari;
    $catatanHarga = trim((string) $layanan->catatan_harga);
    $pesanWa = "Halo Ike's Gallery, saya ingin konsultasi mengenai paket \"{$layanan->nama}\"" . ($fleksibel ? ' dan penyesuaian harganya sesuai kebutuhan acara saya.' : '.');
@endphp
<style>#slider{scrollbar-width:none}#slider::-webkit-scrollbar{display:none}</style>
<section class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-10 sm:py-14">
    <a href="{{ route('katalog') }}" class="text-sm text-burgundy hover:text-gold-dark transition">← Kembali ke Katalog</a>

    <div class="mt-6 grid lg:grid-cols-2 gap-8 lg:gap-12 items-start">
        {{-- Galeri foto: geser/klik panah, seperti carousel --}}
        <div>
            <div class="relative rounded-2xl overflow-hidden border border-gold/20 shadow-md bg-white">
                <div id="slider" class="flex overflow-x-auto snap-x snap-mandatory scroll-smooth">
                    @forelse ($foto as $u)
                        <div class="img-fallback w-full shrink-0 snap-center aspect-[4/3]">
                            <img src="{{ $u }}" alt="{{ $layanan->nama }}, foto {{ $loop->iteration }}" loading="{{ $loop->first ? 'eager' : 'lazy' }}" class="w-full h-full object-cover" onerror="this.remove()">
                        </div>
                    @empty
                        <div class="img-fallback w-full shrink-0 aspect-[4/3]"></div>
                    @endforelse
                </div>
                @if ($jumlah > 1)
                    <button type="button" id="prev" aria-label="Foto sebelumnya" class="absolute left-3 top-1/2 -translate-y-1/2 w-9 h-9 rounded-full bg-white/90 text-burgundy shadow hover:bg-white text-xl leading-none">‹</button>
                    <button type="button" id="next" aria-label="Foto berikutnya" class="absolute right-3 top-1/2 -translate-y-1/2 w-9 h-9 rounded-full bg-white/90 text-burgundy shadow hover:bg-white text-xl leading-none">›</button>
                    <span id="counter" class="absolute top-3 right-3 bg-black/55 text-white text-[11px] px-2.5 py-1 rounded-full">1 / {{ $jumlah }}</span>
                @endif
                @if ($layanan->label)<span class="absolute top-3 left-3 bg-gold text-burgundy-dark text-[11px] font-semibold px-3 py-1 rounded-full shadow">{{ $layanan->label }}</span>@endif
            </div>
            @if ($jumlah > 1)
                <div class="mt-3 flex gap-2 overflow-x-auto pb-1">
                    @foreach ($foto as $u)
                        <button type="button" data-thumb="{{ $loop->index }}" class="shrink-0 w-16 h-16 rounded-lg overflow-hidden border-2 border-transparent opacity-70 hover:opacity-100 transition">
                            <img src="{{ $u }}" alt="" loading="lazy" class="w-full h-full object-cover">
                        </button>
                    @endforeach
                </div>
            @endif
        </div>

        {{-- Detail layanan --}}
        <div>
            <p class="text-[11px] uppercase tracking-wider text-gold-dark mb-1">{{ $layanan->kategori }}</p>
            <h1 class="font-serif text-3xl text-burgundy leading-tight">{{ $layanan->nama }}</h1>
            <p class="mt-3 text-sm text-charcoal/75 leading-relaxed">{{ $layanan->deskripsi }}</p>

            <div class="mt-6 pt-5 border-t border-gold/30">
                @if ($fleksibel)
                    <span class="inline-block mb-1.5 text-[10px] font-medium uppercase tracking-wider text-gold-dark bg-gold/15 border border-gold/40 rounded-full px-2.5 py-0.5">Harga bisa disesuaikan</span>
                @else
                    <p class="mb-1 text-[11px] uppercase tracking-wider text-charcoal/50">Harga tetap</p>
                @endif
                <p class="font-serif text-2xl text-burgundy">{{ $layanan->label_harga }}</p>
                @if ($catatanHarga !== '')<p class="mt-1.5 text-xs italic text-charcoal/60 leading-snug">{{ $catatanHarga }}</p>@endif
            </div>

            @if ($layanan->daftar_benefit)
                <div class="mt-6">
                    <p class="text-[11px] uppercase tracking-wider text-gold-dark mb-3">Isi / Benefit Paket</p>
                    <ul class="space-y-2">
                        @foreach ($layanan->daftar_benefit as $b)
                            <li class="flex items-start gap-2 text-sm text-charcoal/80 leading-snug">
                                <svg class="w-4 h-4 mt-0.5 shrink-0 text-gold" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-7.5 7.5a1 1 0 01-1.4 0L3.3 9.7a1 1 0 111.4-1.4l3.8 3.8 6.8-6.8a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                                <span>{{ $b }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="mt-8 flex flex-col sm:flex-row gap-3">
                <a href="{{ route('pemesanan.create', ['layanan' => $layanan->id]) }}" class="text-center text-sm font-medium bg-burgundy hover:bg-burgundy-light text-white px-6 py-3 rounded-full transition">Pesan Sekarang</a>
                <a href="{{ $wa->urlChatOwner($pesanWa) }}" target="_blank" rel="noopener" class="text-center text-sm font-medium border border-gold text-burgundy hover:bg-gold/10 px-6 py-3 rounded-full transition">{{ $fleksibel ? 'Konsultasi & Sesuaikan Harga' : 'Konsultasi via WhatsApp' }}</a>
            </div>
        </div>
    </div>
</section>
@endsection
@push('scripts')
<script>
const s = document.getElementById('slider');
if (s) {
    const n = s.children.length, counter = document.getElementById('counter'), thumbs = [...document.querySelectorAll('[data-thumb]')];
    const cur = () => Math.round(s.scrollLeft / s.clientWidth);
    const go = i => s.scrollTo({ left: s.clientWidth * Math.max(0, Math.min(n - 1, i)), behavior: 'smooth' });
    const sync = () => {
        const i = cur();
        if (counter) counter.textContent = (i + 1) + ' / ' + n;
        thumbs.forEach((t, k) => { t.classList.toggle('border-gold', k === i); t.classList.toggle('opacity-100', k === i); });
    };
    s.addEventListener('scroll', sync, { passive: true });
    document.getElementById('prev')?.addEventListener('click', () => go(cur() - 1));
    document.getElementById('next')?.addEventListener('click', () => go(cur() + 1));
    thumbs.forEach(t => t.onclick = () => go(+t.dataset.thumb));
    sync();
}
</script>
@endpush