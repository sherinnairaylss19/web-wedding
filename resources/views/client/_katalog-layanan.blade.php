{{-- Katalog ringkas di form pemesanan: drawer bawah di HP, modal di layar lebar. Buka/tutup, filter, dan "Pilih Paket Ini"
     ditangani public/js/pemesanan-layanan.js. Variabel: $layanan (koleksi Layanan aktif, sama dengan pilihan di dropdown). --}}
<dialog id="dlgKatalog" aria-labelledby="judulKatalog" class="open:flex flex-col w-full max-w-none sm:max-w-4xl max-h-[90vh] mx-auto mt-auto mb-0 sm:my-auto p-0 overflow-hidden rounded-t-2xl sm:rounded-2xl border border-gold/60 bg-ivory text-charcoal shadow-2xl backdrop:bg-burgundy-dark/70">
    <div class="shrink-0 bg-burgundy text-white px-5 sm:px-6 py-4">
        <div class="flex items-start justify-between gap-4">
            <div>
                <p class="text-gold tracking-[0.3em] text-[11px] uppercase">Ike's Gallery</p>
                <h2 id="judulKatalog" class="font-serif text-xl sm:text-2xl">Semua Layanan &amp; Harga</h2>
            </div>
            <button type="button" class="text-gold hover:text-white text-3xl leading-none px-2" aria-label="Tutup katalog" data-tutup-katalog>×</button>
        </div>
        <p class="text-xs text-white/70 mt-1" aria-live="polite" data-katalog-tujuan></p>
    </div>

    <div class="shrink-0 flex flex-wrap gap-2 px-5 sm:px-6 py-3 border-b border-gold/30 bg-white" role="group" aria-label="Filter kategori">
        @foreach (['Semua', 'Wedding', 'Catering'] as $kat)
            <button type="button" class="tab {{ $kat === 'Semua' ? 'tab-active' : '' }}" data-filter="{{ $kat }}" aria-pressed="{{ $kat === 'Semua' ? 'true' : 'false' }}">{{ $kat }}</button>
        @endforeach
    </div>

    <div class="flex-1 min-h-0 overflow-y-auto overscroll-contain p-4 sm:p-6" data-katalog-isi>
        <ul class="grid sm:grid-cols-2 gap-4">
            @foreach ($layanan as $l)
                @php $poin = $l->daftar_benefit; @endphp
                <li data-kartu data-kategori="{{ $l->kategori }}">
                    <article class="h-full flex flex-col rounded-2xl border border-gold/40 bg-white p-4">
                        <p class="text-[10px] tracking-[0.25em] uppercase font-semibold text-gold-dark">{{ $l->kategori }}</p>
                        <h3 class="font-serif text-lg text-burgundy leading-snug mt-1">{{ $l->nama }}</h3>
                        <p class="font-semibold text-burgundy mt-1">{{ $l->label_harga }}</p>

                        @if ($poin)
                            <ul class="mt-3 space-y-1 text-xs text-charcoal/70">
                                @foreach (array_slice($poin, 0, 4) as $p)
                                    <li class="flex gap-2"><span class="text-gold-dark" aria-hidden="true">✦</span><span>{{ $p }}</span></li>
                                @endforeach
                            </ul>
                            @if (count($poin) > 4)
                                <details class="mt-1 text-xs text-charcoal/70">
                                    <summary class="cursor-pointer font-medium text-burgundy">+{{ count($poin) - 4 }} benefit lainnya</summary>
                                    <ul class="mt-1 space-y-1">
                                        @foreach (array_slice($poin, 4) as $p)
                                            <li class="flex gap-2"><span class="text-gold-dark" aria-hidden="true">✦</span><span>{{ $p }}</span></li>
                                        @endforeach
                                    </ul>
                                </details>
                            @endif
                        @else
                            <p class="mt-3 text-xs text-charcoal/50">Rincian benefit belum diisi.</p>
                        @endif

                        <div class="mt-auto pt-4">
                            <button type="button" class="btn btn-p w-full border border-gold/50 disabled:opacity-40 disabled:cursor-not-allowed" data-pilih-paket="{{ $l->id }}">Pilih Paket Ini</button>
                        </div>
                    </article>
                </li>
            @endforeach
        </ul>
        <p class="text-sm text-charcoal/60 text-center py-8" data-katalog-kosong hidden>Belum ada layanan pada kategori ini.</p>
    </div>
</dialog>
