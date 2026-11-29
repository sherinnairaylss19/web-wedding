@props(['t', 'detail' => false])
{{-- Ringkasan testimoni milik pelanggan: status + artinya. Dengan `detail`, rating dan isi ikut ditampilkan.
     Dipakai di halaman Status Pesanan. Semua teks pengguna di-escape lewat {{ }}. --}}
<div {{ $attributes }}>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="font-serif text-lg text-burgundy">Testimoni Anda</h2>
        <x-badge :t="$t->status_tampil" />
    </div>
    <p class="text-xs text-charcoal/60 mt-2 leading-relaxed">{{ $t->keteranganPelanggan() }}</p>
    @if ($detail)
        <div class="mt-4 rounded-xl bg-ivory border border-gold/30 p-4">
            <x-stars :n="$t->rating" />
            <p class="mt-2 text-sm text-charcoal/80 leading-relaxed whitespace-pre-line break-words">{{ $t->isi }}</p>
            @if ($t->foto_url)<a href="{{ $t->foto_url }}" target="_blank" rel="noopener" class="inline-block mt-3"><img src="{{ $t->foto_url }}" alt="Foto testimoni Anda" loading="lazy" class="h-24 rounded-lg border border-gold/40 object-cover" onerror="this.parentElement.remove()"></a>@endif
        </div>
    @endif
</div>
