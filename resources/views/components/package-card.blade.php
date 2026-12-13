{{-- Kartu paket (dipakai katalog dan beranda). Hanya presentasi: benefit, jenis harga, dan catatan harga dibaca lewat
     accessor model Layanan (daftar_benefit, label_harga, harga_mulai_dari, tipe_harga_label, catatan_harga, ada_diskon,
     persen_hemat, lencana) sehingga aman untuk layanan lama yang benefit/catatan/harga normalnya kosong. Perhitungan pesanan dan invoice tidak memakai teks ini. --}}
@props(['p'])
@php
    $batasBenefit = 4;                                   // poin benefit yang langsung tampil; sisanya dilipat
    $benefit = $p->daftar_benefit;
    $benefitUtama = array_slice($benefit, 0, $batasBenefit);
    $benefitSisa = array_slice($benefit, $batasBenefit);
    $fleksibel = $p->harga_mulai_dari;
    $catatanHarga = trim((string) $p->catatan_harga);
    $lencana = $p->lencana;

    $pelanggan = Auth::guard('pelanggan')->user();
    $pesananDiskusi = null;

    if ($pelanggan) {
        $pesananDiskusi = \App\Models\Pemesanan::query()
            ->where('pelanggan_id', $pelanggan->id)
            ->latest('id')
            ->first();
    }

    $urlRequestLayanan = match (true) {
        $pelanggan && $pesananDiskusi => route('pemesanan.status', $pesananDiskusi) . '#diskusi-pesanan',
        $pelanggan => route('pemesanan.create', ['layanan' => $p->id]),
        default => route('akun') . '#diskusi-pesanan',
    };
@endphp
{{-- Semua kartu polos; warna dan animasi hanya pada kartu yang diklik (gaya .paket-kartu di public/css/ikes.css). --}}
<article class="paket-kartu h-full rounded-2xl overflow-hidden flex flex-col">
    <div class="img-fallback relative aspect-[16/10] overflow-hidden">
        @if ($p->foto_url)<img src="{{ $p->foto_url }}" alt="{{ $p->nama }}" loading="lazy" class="w-full h-full object-cover" onerror="this.remove()">@endif
    </div>
    <div class="p-5 flex flex-col flex-1">
        <p class="text-[11px] uppercase tracking-wider text-gold-dark mb-1">{{ $p->kategori }}</p>
        <div class="flex flex-wrap items-center gap-2">
            <h4 class="font-display font-semibold text-2xl text-burgundy leading-tight">{{ $p->nama }}</h4>
            @if ($lencana)<span data-lencana class="bg-[#800020] text-white border border-gold text-[10px] font-semibold uppercase tracking-wider px-2.5 py-1 rounded-full">{{ $lencana }}</span>@endif
        </div>
        <p class="text-sm text-charcoal/70 mt-2 leading-relaxed sm:min-h-[4.5rem]">{{ $p->deskripsi }}</p>

        {{-- Baris diskon selalu disediakan tingginya agar harga utama antar-kartu tetap rapi. --}}
        <div class="mt-4">
            <div class="min-h-[1.5rem] flex flex-wrap items-center gap-2">
                @if ($p->ada_diskon)
                    <del data-harga-normal class="text-sm text-charcoal/50"><span class="sr-only">Harga normal </span>{{ rupiah($p->harga_normal) }}</del>
                    @if ($p->persen_hemat)
                        <span data-hemat class="text-[11px] font-semibold text-[#800020] bg-[#800020]/10 rounded-full px-2.5 py-0.5">Hemat {{ $p->persen_hemat }}%</span>
                    @endif
                @endif
            </div>
            <p data-label-harga class="mt-1 font-display font-bold text-burgundy leading-tight {{ $fleksibel ? 'text-2xl' : 'text-3xl' }}">{{ $p->label_harga }}</p>
            @if ($fleksibel)
                <span title="{{ $p->tipe_harga_label }}" class="inline-block mt-2 text-[10px] font-medium uppercase tracking-wider text-gold-dark bg-gold/15 border border-gold/40 rounded-full px-2.5 py-0.5">Harga bisa disesuaikan</span>
            @else
                <p class="mt-1.5 text-[11px] uppercase tracking-wider text-charcoal/50">Harga tetap</p>
            @endif
            @if ($catatanHarga !== '')
                <p data-catatan-harga class="mt-1.5 text-xs italic text-charcoal/60 leading-snug">{{ $catatanHarga }}</p>
            @endif
        </div>

        {{-- Area benefit meregang agar tombol di semua kartu sejajar di bagian bawah. --}}
        <div class="flex-1 mt-4 pt-4 border-t border-gold/30">
            @if ($benefit)
                <div data-benefit>
                    <p class="text-sm font-semibold text-burgundy mb-3">Benefit Paket</p>
                    <ul class="space-y-2.5">
                        @foreach ($benefitUtama as $b)
                            <li class="flex items-start gap-2.5 text-[13px] text-charcoal/80 leading-snug">
                                <svg class="w-4 h-4 mt-px shrink-0 text-gold-dark" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-7.5 7.5a1 1 0 01-1.4 0L3.3 9.7a1 1 0 111.4-1.4l3.8 3.8 6.8-6.8a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                                <span>{{ $b }}</span>
                            </li>
                        @endforeach
                    </ul>
                    @if ($benefitSisa)
                        <details class="group mt-2">
                            <summary class="cursor-pointer select-none list-none py-1 text-[13px] font-semibold text-[#800020] hover:text-gold-dark transition [&::-webkit-details-marker]:hidden">
                                <span class="group-open:hidden">Lihat semua benefit (+{{ count($benefitSisa) }}) <span aria-hidden="true">▾</span></span>
                                <span class="hidden group-open:inline">Tutup daftar benefit <span aria-hidden="true">▴</span></span>
                            </summary>
                            <ul class="space-y-2.5 mt-2">
                                @foreach ($benefitSisa as $b)
                                    <li class="flex items-start gap-2.5 text-[13px] text-charcoal/80 leading-snug">
                                        <svg class="w-4 h-4 mt-px shrink-0 text-gold-dark" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 010 1.4l-7.5 7.5a1 1 0 01-1.4 0L3.3 9.7a1 1 0 111.4-1.4l3.8 3.8 6.8-6.8a1 1 0 011.4 0z" clip-rule="evenodd"/></svg>
                                        <span>{{ $b }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </div>
            @endif
        </div>

        {{-- Ketiga aksi memakai gaya tombol yang sama; berwarna dan beranimasi saat diklik. --}}
        <div class="mt-5 flex flex-col gap-2">
            <a data-aksi="pesan" href="{{ route('pemesanan.create', ['layanan' => $p->id]) }}" class="paket-tombol flex items-center justify-center gap-3 text-sm font-semibold px-4 py-3 rounded-full">
                Pesan Sekarang
                <span aria-hidden="true" class="paket-panah place-items-center w-6 h-6 rounded-full bg-gold text-burgundy-dark">↗</span>
            </a>
            <a data-aksi="request-layanan" href="{{ $urlRequestLayanan }}" class="paket-tombol flex items-center justify-center gap-3 text-center text-sm font-semibold px-4 py-3 rounded-full">
                Request Layanan
                <span aria-hidden="true" class="paket-panah shrink-0 place-items-center w-6 h-6 rounded-full bg-gold text-burgundy-dark">↗</span>
            </a>
            <a data-aksi="detail" href="{{ route('layanan.detail', $p) }}" class="paket-tombol flex items-center justify-center gap-3 text-sm font-semibold px-4 py-3 rounded-full">
                Lihat Layanan
                <span aria-hidden="true" class="paket-panah place-items-center w-6 h-6 rounded-full bg-gold text-burgundy-dark">↗</span>
            </a>
        </div>
    </div>
</article>

@once
<script>
// Klik pada kartu menandainya sebagai pilihan; klik di luar kartu mengembalikan semua ke polos.
document.addEventListener('click', function (e) {
    const dipilih = e.target.closest('.paket-kartu');
    document.querySelectorAll('.paket-kartu').forEach(k => k.classList.toggle('dipilih', k === dipilih));

    const tombol = e.target.closest('.paket-tombol');
    document.querySelectorAll('.paket-tombol').forEach(t => {
        t.classList.toggle('diklik', t === tombol);
        if (t !== tombol && typeof t.blur === 'function') {
            t.blur();
        }
    });
});
// Saat kembali lewat tombol Back, halaman tampil polos lagi.
window.addEventListener('pageshow', () => {
    document.querySelectorAll('.dipilih, .diklik').forEach(x => x.classList.remove('dipilih', 'diklik'));
    document.querySelectorAll('.paket-tombol').forEach(t => {
        if (typeof t.blur === 'function') {
            t.blur();
        }
    });
});
</script>
@endonce