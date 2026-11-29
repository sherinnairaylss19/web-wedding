@props(['t'])
{{-- Kartu testimoni publik. Semua teks dari pengguna (isi, nama klien) dicetak dengan {{ }} sehingga di-escape;
     whitespace-pre-line + break-words menjaga baris baru dan mencegah teks panjang tanpa spasi merusak tata letak. --}}
@php $nama = $t->namaKlien(); @endphp
<figure class="bg-white rounded-2xl p-6 shadow-lg border-t-4 border-gold flex flex-col min-w-0">
    <svg aria-hidden="true" class="w-8 h-8 text-gold/40 mb-3" fill="currentColor" viewBox="0 0 24 24"><path d="M9.5 6C6.5 7 4 10 4 14v4h6v-6H7c0-2 1-3.5 3-4.3L9.5 6zm10 0c-3 1-5.5 4-5.5 8v4h6v-6h-3c0-2 1-3.5 3-4.3L19.5 6z"/></svg>
    <blockquote class="text-sm text-charcoal/80 leading-relaxed flex-1 whitespace-pre-line break-words">{{ $t->isi }}</blockquote>
    @if ($t->foto_url)<a href="{{ $t->foto_url }}" target="_blank" rel="noopener" class="mt-4 block"><img src="{{ $t->foto_url }}" alt="Foto dari {{ $nama }}" loading="lazy" class="w-full h-40 object-cover rounded-xl border border-gold/30" onerror="this.parentElement.remove()"></a>@endif
    <figcaption class="mt-5 pt-5 border-t border-gray-100 flex items-center gap-3">
        <span class="w-12 h-12 rounded-full bg-burgundy text-gold border-2 border-gold flex items-center justify-center font-serif font-semibold shrink-0" aria-hidden="true">{{ $t->inisial() }}</span>
        <span class="min-w-0">
            <span class="block font-medium text-burgundy text-sm truncate">{{ $nama }}</span>
            <span class="flex items-center mt-0.5"><x-stars :n="$t->rating" /></span>
            @if ($t->pemesanan?->tanggal_acara)<span class="block text-[11px] text-charcoal/50 mt-0.5">Acara: {{ tgl_long($t->pemesanan->tanggal_acara) }}</span>@endif
        </span>
    </figcaption>
</figure>
