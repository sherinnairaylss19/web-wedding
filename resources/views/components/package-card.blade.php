{{-- Kartu paket (dipakai katalog dan beranda). Hanya presentasi: benefit, jenis harga, dan catatan harga dibaca lewat
     accessor model Layanan (daftar_benefit, label_harga, harga_mulai_dari, tipe_harga_label, catatan_harga) sehingga aman
     untuk layanan lama yang benefit/catatannya kosong. Perhitungan pesanan dan invoice tidak memakai teks ini. --}}
@props(['p'])
@php
    $batasBenefit = 4;                                   // poin benefit yang langsung tampil; sisanya dilipat
    $benefit = $p->daftar_benefit;
    $benefitUtama = array_slice($benefit, 0, $batasBenefit);
    $benefitSisa = array_slice($benefit, $batasBenefit);
    $fleksibel = $p->harga_mulai_dari;
    $catatanHarga = trim((string) $p->catatan_harga);

    $pesanKonsultasi = $fleksibel
        ? "Halo Ike's Gallery, saya ingin konsultasi paket \"{$p->nama}\" dan penyesuaian harganya sesuai kebutuhan acara saya."
        : "Halo Ike's Gallery, saya ingin konsultasi mengenai paket \"{$p->nama}\".";
    $urlKonsultasi = app(\App\Services\WhatsAppService::class)->urlChatOwner($pesanKonsultasi);
@endphp
<article class="card-lift h-full bg-white rounded-2xl overflow-hidden border border-gold/20 shadow-md flex flex-col fade-in">
    <div class="img-fallback relative aspect-[4/3] overflow-hidden">
        @if ($p->foto_url)<img src="{{ $p->foto_url }}" alt="{{ $p->nama }}" loading="lazy" class="w-full h-full object-cover" onerror="this.remove()">@endif
        @if ($p->label)<span class="absolute top-3 left-3 bg-gold text-burgundy-dark text-[11px] font-semibold px-3 py-1 rounded-full shadow">{{ $p->label }}</span>@endif
    </div>
    <div class="p-5 flex flex-col flex-1">
        <p class="text-[11px] uppercase tracking-wider text-gold-dark mb-1">{{ $p->kategori }}</p>
        <h4 class="font-serif text-lg text-burgundy leading-snug">{{ $p->nama }}</h4>
        <p class="text-sm text-charcoal/70 mt-2 leading-relaxed">{{ $p->deskripsi }}</p>

        {{-- Area benefit meregang agar blok harga dan tombol di semua kartu sejajar di bagian bawah. --}}
        <div class="flex-1 mt-4">
            @if ($benefit)
                <div data-benefit>
                    <p class="text-[11px] uppercase tracking-wider text-gold-dark mb-2">Benefit Paket</p>
                    <ul class="space-y-1.5">
                        @foreach ($benefitUtama as $b)
                            <li class="flex items-start gap-2 text-[13px] text-charcoal/80 leading-snug">
                                <svg class="w-4 h-4 mt-px shrink-0 text-gold" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-7.5 7.5a1 1 0 01-1.4 0L3.3 9.7a1 1 0 111.4-1.4l3.8 3.8 6.8-6.8a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                                <span>{{ $b }}</span>
                            </li>
                        @endforeach
                    </ul>
                    @if ($benefitSisa)
                        <details class="group mt-1">
                            <summary class="cursor-pointer select-none list-none py-1 text-xs font-medium text-burgundy hover:text-gold-dark transition [&::-webkit-details-marker]:hidden">
                                <span class="group-open:hidden">Lihat semua benefit (+{{ count($benefitSisa) }})</span>
                                <span class="hidden group-open:inline">Tutup daftar benefit</span>
                            </summary>
                            <ul class="space-y-1.5 mt-1.5">
                                @foreach ($benefitSisa as $b)
                                    <li class="flex items-start gap-2 text-[13px] text-charcoal/80 leading-snug">
                                        <svg class="w-4 h-4 mt-px shrink-0 text-gold" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-7.5 7.5a1 1 0 01-1.4 0L3.3 9.7a1 1 0 111.4-1.4l3.8 3.8 6.8-6.8a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                                        <span>{{ $b }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </div>
            @endif
        </div>

        <div class="mt-4 pt-4 border-t border-gold/30">
            @if ($fleksibel)
                <span title="{{ $p->tipe_harga_label }}" class="inline-block mb-1.5 text-[10px] font-medium uppercase tracking-wider text-gold-dark bg-gold/15 border border-gold/40 rounded-full px-2.5 py-0.5">Harga bisa disesuaikan</span>
            @else
                <p class="mb-1 text-[11px] uppercase tracking-wider text-charcoal/50">Harga tetap</p>
            @endif
            <p data-label-harga class="font-semibold text-burgundy leading-snug">{{ $p->label_harga }}</p>
            @if ($catatanHarga !== '')
                <p data-catatan-harga class="mt-1.5 text-xs italic text-charcoal/60 leading-snug">{{ $catatanHarga }}</p>
            @endif
        </div>

        <div class="mt-4 flex flex-col gap-2">
            <a data-aksi="pesan" href="{{ route('pemesanan.create', ['layanan' => $p->id]) }}" class="text-center text-sm font-medium bg-burgundy hover:bg-burgundy-light text-white px-4 py-2.5 rounded-full transition">Pesan Sekarang</a>
            <a data-aksi="konsultasi" href="{{ $urlKonsultasi }}" target="_blank" rel="noopener" class="text-center text-sm font-medium border border-gold text-burgundy hover:bg-gold/10 px-4 py-2.5 rounded-full transition">{{ $fleksibel ? 'Konsultasi & Sesuaikan Harga' : 'Konsultasi Paket' }}</a>
        </div>
    </div>
</article>
