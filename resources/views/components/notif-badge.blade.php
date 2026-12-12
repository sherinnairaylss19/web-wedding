{{-- Lencana jumlah notifikasi belum dibaca (tahap 5E). Tidak tampil bila 0. Burgundy dengan teks dan cincin emas agar terbaca di latar putih, burgundy gelap, maupun emas. --}}
@props(['n' => 0])
@if ((int) $n > 0)
    <span {{ $attributes->merge(['class' => 'inline-flex items-center justify-center min-w-[1.25rem] h-5 px-1.5 rounded-full bg-burgundy text-gold ring-1 ring-gold text-[11px] font-bold leading-none']) }} aria-label="{{ (int) $n }} notifikasi belum dibaca">{{ (int) $n > 99 ? '99+' : (int) $n }}</span>
@endif
