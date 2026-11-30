{{-- Checklist kesiapan acara (baca-saja): progress bar + lini masa tahapan. Data dari MilestonePesananService::ringkasan().
     Semua teks dicetak dengan {{ }} (ter-escape); lebar bar hanya berasal dari bilangan bulat 0-100 buatan server. --}}
@if ($kesiapan['ada'])
@php
    $warnaStatus = ['Selesai' => 'b-green', 'Berjalan' => 'b-blue', 'Menunggu' => 'b-gray', 'Dihentikan' => 'b-red'];
@endphp
<div id="kesiapan-acara" class="card overflow-hidden scroll-mt-28">
    <div class="px-6 py-4 border-b border-gold/20">
        <h2 class="font-serif text-lg text-burgundy">Kesiapan Acara</h2>
        <p class="text-xs text-charcoal/60 mt-1">Pantau tahapan persiapan acara Anda. Tahapan diperbarui oleh tim kami; halaman ini hanya untuk dilihat.</p>
    </div>

    <div class="p-6 sm:p-8">
        <div class="flex items-end justify-between gap-4">
            <p class="text-xs uppercase tracking-wider text-charcoal/50">{{ $kesiapan['selesai'] }} dari {{ $kesiapan['total'] }} tahapan selesai</p>
            <p class="font-serif text-3xl leading-none text-burgundy">{{ $kesiapan['persen'] }}%</p>
        </div>
        <div class="mt-3 h-3 rounded-full bg-ivory border border-gold/40 overflow-hidden" role="progressbar" aria-label="Persentase kesiapan acara" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $kesiapan['persen'] }}">
            <div class="h-full rounded-full" style="width: {{ (int) $kesiapan['persen'] }}%; background: linear-gradient(90deg, #4A0E17, #800020 55%, #D4AF37);"></div>
        </div>

        <ol class="mt-8">
            @foreach ($kesiapan['tahap'] as $t)
                @php $selesai = $t['status'] === 'Selesai'; $berjalan = $t['status'] === 'Berjalan'; @endphp
                <li class="flex gap-4" @if ($berjalan) aria-current="step" @endif>
                    <div class="flex flex-col items-center">
                        @if ($selesai)
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-burgundy text-gold text-sm font-semibold" aria-hidden="true">✓</span>
                        @elseif ($berjalan)
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border-2 border-gold bg-ivory text-burgundy text-sm font-semibold" aria-hidden="true">{{ $t['nomor'] }}</span>
                        @else
                            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-gray-300 bg-white text-charcoal/40 text-sm" aria-hidden="true">{{ $t['nomor'] }}</span>
                        @endif
                        @unless ($loop->last)<span class="mt-1 w-0 flex-1 border-l border-gold/30"></span>@endunless
                    </div>
                    <div class="min-w-0 flex-1 {{ $loop->last ? '' : 'pb-6' }}">
                        <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                            <p class="font-medium {{ $selesai || $berjalan ? 'text-burgundy' : 'text-charcoal/60' }}">{{ $t['judul'] }}</p>
                            <span class="badge {{ $warnaStatus[$t['status']] ?? 'b-gray' }}">{{ $t['status'] }}</span>
                        </div>
                        @if ($t['selesai_pada'])
                            <p class="mt-0.5 text-xs text-charcoal/60">Selesai pada {{ $t['selesai_pada']->translatedFormat('j M Y, H:i') }} WIB</p>
                        @endif
                        @if ($t['catatan'])
                            <p class="mt-1.5 text-xs text-charcoal/70 whitespace-pre-line">{{ $t['catatan'] }}</p>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
    </div>
</div>
@endif
