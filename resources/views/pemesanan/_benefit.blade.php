{{-- Benefit satu baris layanan. $d = DetailPemesanan; $tandai = tampilkan penanda "Perlu penawaran" (pesanan masih berjalan).
     Dipakai di detail admin, status, ringkasan, dan Akun Saya. Memakai <span> agar sah di dalam <dd> maupun <td>. --}}
@php
    $final = $d->benefitFinal();
    $ditambah = $d->benefitDitambah();
    $dihapus = $d->benefitDihapus();
@endphp
@if (($tandai ?? false) && $d->perluPenawaran())
    <span class="inline-block mt-1 rounded-full border border-gold bg-burgundy px-2.5 py-0.5 text-[10px] font-semibold uppercase tracking-wider text-gold">Perlu penawaran</span>
@endif
@if ($d->benefitDiubah() || $final !== [])
    <span class="block mt-1 text-left text-xs font-normal text-charcoal/70">
        <span class="block font-medium text-burgundy">
            Benefit:
            @if (! $d->benefitDiubah()) sesuai katalog
            @elseif ($final === []) semua dikosongkan
            @else diubah dari katalog
            @endif
        </span>
        @foreach ($final as $poin)
            <span class="block">• {{ $poin }}@if (in_array($poin, $ditambah, true)) <span class="ml-1 rounded border border-gold/60 px-1 text-[10px] font-semibold text-gold-dark">Ditambah</span>@endif</span>
        @endforeach
        @foreach ($dihapus as $poin)
            <span class="block text-charcoal/50">• <s>{{ $poin }}</s> <span class="ml-1 text-[10px] font-semibold text-red-700">Dihapus</span></span>
        @endforeach
    </span>
@endif
