@extends('layouts.public')
@section('title', $layanan->nama . " – Ike's Gallery")
@section('content')
@inject('wa', 'App\Services\WhatsAppService')
@php
    $foto = array_values(array_filter($layanan->semua_foto));
    $jumlah = count($foto);
    $benefit = $layanan->daftar_benefit;
    $lencana = $layanan->lencana;
    $fleksibel = $layanan->harga_mulai_dari;
    $catatanHarga = trim((string) $layanan->catatan_harga);
    $pesanWa = "Halo Ike's Gallery, saya ingin konsultasi mengenai paket \"{$layanan->nama}\""
        . ($fleksibel ? ' dan penyesuaian harganya sesuai kebutuhan acara saya.' : '.')
        . "\n\nKategori: {$layanan->kategori}\nHarga: {$layanan->label_harga}";
@endphp
<style>#slider{scrollbar-width:none}#slider::-webkit-scrollbar{display:none}</style>
<section class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-10 sm:py-14">
    <a href="{{ route('katalog') }}" class="text-sm text-burgundy hover:text-gold-dark transition">← Kembali ke Katalog</a>

    <div class="mt-6 grid grid-cols-1 lg:grid-cols-2 gap-8 lg:gap-12 items-start">
        {{-- Galeri foto: geser, klik panah, atau klik thumbnail --}}
        <div class="min-w-0">
            <div class="relative rounded-2xl overflow-hidden border border-gold/20 shadow-md bg-white">
                <div id="slider" tabindex="0" aria-label="Foto paket" class="flex overflow-x-auto snap-x snap-mandatory scroll-smooth">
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
                    <span id="counter" aria-live="polite" class="absolute top-3 right-3 bg-black/55 text-white text-[11px] px-2.5 py-1 rounded-full">1 / {{ $jumlah }}</span>
                @endif
                @if ($lencana)<span data-lencana class="absolute top-3 left-3 bg-[#800020] text-white border border-gold text-[11px] font-semibold uppercase tracking-wider px-3 py-1 rounded-full shadow">{{ $lencana }}</span>@endif
            </div>
            @if ($jumlah > 1)
                <div class="mt-3 flex gap-2 overflow-x-auto pb-1">
                    @foreach ($foto as $u)
                        <button type="button" data-thumb="{{ $loop->index }}" aria-label="Tampilkan foto {{ $loop->iteration }}" class="img-fallback shrink-0 w-16 h-16 rounded-lg overflow-hidden border-2 transition hover:opacity-100 {{ $loop->first ? 'border-gold opacity-100' : 'border-transparent opacity-60' }}">
                            <img src="{{ $u }}" alt="" loading="lazy" class="w-full h-full object-cover" onerror="this.remove()">
                        </button>
                    @endforeach
                </div>
            @endif
        </div>

        {{-- Detail layanan --}}
        <div class="min-w-0 break-words">
            <p class="text-[11px] uppercase tracking-wider text-gold-dark mb-1">{{ $layanan->kategori }}</p>
            <h1 class="font-serif text-3xl text-burgundy leading-tight">{{ $layanan->nama }}</h1>
            <p class="mt-3 text-sm text-charcoal/75 leading-relaxed">{{ $layanan->deskripsi }}</p>

            <div class="mt-6 pt-5 border-t border-gold/30">
                @if ($layanan->ada_diskon)
                    <div class="mb-1 flex flex-wrap items-center gap-2">
                        <del data-harga-normal class="text-base text-charcoal/50"><span class="sr-only">Harga normal </span>{{ rupiah($layanan->harga_normal) }}</del>
                        @if ($layanan->persen_hemat)
                            <span data-hemat class="text-xs font-semibold text-[#800020] bg-[#800020]/10 rounded-full px-2.5 py-0.5">Hemat {{ $layanan->persen_hemat }}%</span>
                        @endif
                    </div>
                @endif
                <p data-label-harga class="font-serif text-3xl font-semibold text-burgundy">{{ $layanan->label_harga }}</p>
                @if ($fleksibel)
                    <span class="inline-block mt-2 text-[10px] font-medium uppercase tracking-wider text-gold-dark bg-gold/15 border border-gold/40 rounded-full px-2.5 py-0.5">Harga bisa disesuaikan</span>
                @else
                    <p class="mt-1.5 text-[11px] uppercase tracking-wider text-charcoal/50">Harga tetap</p>
                @endif
                @if ($catatanHarga !== '')<p data-catatan-harga class="mt-1.5 text-xs italic text-charcoal/60 leading-snug">{{ $catatanHarga }}</p>@endif
            </div>

            @if ($benefit)
                <div data-benefit class="mt-6">
                    <p class="text-[11px] uppercase tracking-wider text-gold-dark mb-3">Isi / Benefit Paket</p>
                    <ul class="space-y-2">
                        @foreach ($benefit as $b)
                            <li class="flex items-start gap-2 text-sm text-charcoal/80 leading-snug">
                                <svg class="w-4 h-4 mt-0.5 shrink-0 text-gold" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-7.5 7.5a1 1 0 01-1.4 0L3.3 9.7a1 1 0 111.4-1.4l3.8 3.8 6.8-6.8a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                                <span class="min-w-0">{{ $b }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="mt-8 flex flex-col sm:flex-row gap-3">
                <a data-aksi="pesan" href="{{ route('pemesanan.create', ['layanan' => $layanan->id]) }}" class="text-center text-sm font-medium bg-burgundy hover:bg-burgundy-light text-white px-6 py-3 rounded-full transition">Pesan Sekarang</a>
                <a data-aksi="konsultasi" href="{{ $wa->urlChatOwner($pesanWa) }}" target="_blank" rel="noopener" class="text-center text-sm font-medium border border-gold text-burgundy hover:bg-gold/10 px-6 py-3 rounded-full transition">{{ $fleksibel ? 'Konsultasi & Sesuaikan Harga' : 'Konsultasi via WhatsApp' }}</a>
            </div>
        </div>
    </div>
</section>
@endsection
@push('scripts')
<script>
const s = document.getElementById('slider');
const thumbs = [...document.querySelectorAll('[data-thumb]')];
if (s && thumbs.length > 1) {
    const n = thumbs.length, counter = document.getElementById('counter');
    let i = 0, timer;
    const sync = () => {
        counter.textContent = (i + 1) + ' / ' + n;
        thumbs.forEach((t, k) => {
            const aktif = k === i;
            t.classList.toggle('border-gold', aktif);
            t.classList.toggle('opacity-100', aktif);
            t.classList.toggle('border-transparent', !aktif);
            t.classList.toggle('opacity-60', !aktif);
            t.setAttribute('aria-current', aktif);
        });
    };
    // Indeks disimpan sendiri agar klik beruntun tidak terbaca dari posisi gulir yang masih bergerak.
    const go = k => { i = (k + n) % n; s.scrollTo({ left: s.clientWidth * i, behavior: 'smooth' }); sync(); };
    // Geser manual (sentuh/trackpad): baca posisi setelah gulir berhenti.
    s.addEventListener('scroll', () => { clearTimeout(timer); timer = setTimeout(() => { i = Math.round(s.scrollLeft / s.clientWidth); sync(); }, 120); }, { passive: true });
    document.getElementById('prev').onclick = () => go(i - 1);
    document.getElementById('next').onclick = () => go(i + 1);
    thumbs.forEach(t => t.onclick = () => go(+t.dataset.thumb));
    s.addEventListener('keydown', e => {
        if (e.key === 'ArrowLeft') { e.preventDefault(); go(i - 1); }
        if (e.key === 'ArrowRight') { e.preventDefault(); go(i + 1); }
    });
    window.addEventListener('resize', () => s.scrollTo({ left: s.clientWidth * i, behavior: 'instant' }));
    sync();
}
</script>
@endpush
