{{-- Kartu satu pesanan di halaman Akun Saya. Variabel: $p (Pemesanan dengan klien, detail.layanan, testimoni) dan
     $layakTestimoni (bool, dari KelayakanTestimoniService: Selesai, belum punya testimoni, milik akun, tidak terhapus). --}}
<article class="card p-5 sm:p-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="text-[11px] uppercase tracking-wider text-charcoal/50">Kode Pemesanan</p>
            <p class="font-mono text-lg font-semibold text-burgundy">{{ $p->kode }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <x-badge :t="$p->status_pemesanan" />
            <x-badge :t="$p->status_pembayaran" />
        </div>
    </div>

    @if ($p->menungguHarga())
        <p role="status" class="mt-4 rounded-xl border border-gold bg-ivory px-4 py-3 text-xs leading-relaxed text-burgundy">{{ \App\Models\Pemesanan::PESAN_MENUNGGU_HARGA }}</p>
    @endif

    <dl class="mt-4 text-sm divide-y divide-gray-100">
        <div class="py-2.5 flex justify-between gap-6">
            <dt class="text-charcoal/60">Jadwal Acara</dt>
            <dd class="text-right font-medium">{{ tgl_long($p->tanggal_acara) }}</dd>
        </div>
        <div class="py-2.5 flex justify-between gap-6">
            <dt class="text-charcoal/60">Lokasi</dt>
            <dd class="text-right font-medium">
                {{ $p->lokasi_acara }}
                @if ($p->lokasi_detail)<span class="block text-xs font-normal text-charcoal/60">{{ $p->lokasi_detail }}</span>@endif
                @if ($p->petaUrl())<a href="{{ $p->petaUrl() }}" target="_blank" rel="noopener" class="block text-xs font-normal text-burgundy underline">Lihat di peta</a>@endif
            </dd>
        </div>
        @if ($p->klien && ($p->klien->alamat || $p->klien->petaUrl()))
            <div class="py-2.5 flex justify-between gap-6">
                <dt class="text-charcoal/60">Alamat Pemesan</dt>
                <dd class="text-right font-medium">
                    {{ $p->klien->alamat ?: '-' }}
                    @if ($p->klien->petaUrl())<a href="{{ $p->klien->petaUrl() }}" target="_blank" rel="noopener" class="block text-xs font-normal text-burgundy underline">Lihat di peta</a>@endif
                </dd>
            </div>
        @endif
        <div class="py-2.5">
            <dt class="text-charcoal/60 mb-2">Rincian Layanan</dt>
            <dd>
                <ul class="space-y-2.5">
                    @foreach ($p->detail as $d)
                        <li class="flex justify-between gap-4">
                            <div class="min-w-0">
                                <p class="font-medium text-burgundy">{{ $d->layanan?->nama ?? 'Layanan dihapus' }} <span class="font-normal text-charcoal/60">× {{ $d->jumlah }}</span></p>
                                @if ($d->custom_request)
                                    <p class="text-xs text-charcoal/60 whitespace-pre-line mt-0.5"><span class="font-medium">Custom request:</span> {{ $d->custom_request }}</p>
                                @endif
                                <p class="text-xs text-charcoal/60 mt-0.5">{{ rupiah($d->harga_satuan) }} × {{ $d->jumlah }}</p>
                                @if ($d->penyesuaian)<span class="block text-xs font-normal text-charcoal/60">Benefit: {{ $d->penyesuaianTeks() }}</span>@endif
                                @include('pemesanan._benefit', ['d' => $d, 'tandai' => $p->menungguHarga()])
                            </div>
                            <span class="whitespace-nowrap">{{ rupiah($d->subtotal) }}</span>
                        </li>
                    @endforeach
                </ul>
            </dd>
        </div>
        {{-- Catatan umum hanya ada di pesanan lama; pesanan baru memakai custom request per layanan. --}}
        @if ($p->catatan)
            <div class="py-2.5 flex justify-between gap-6"><dt class="text-charcoal/60">Catatan</dt><dd class="text-right whitespace-pre-line">{{ $p->catatan }}</dd></div>
        @endif
        <div class="py-3 flex justify-between items-baseline">
            <dt class="font-medium text-burgundy">{{ $p->menungguHarga() ? 'Estimasi Total (belum final)' : 'Estimasi Total' }}</dt>
            <dd class="font-serif text-xl text-burgundy">{{ rupiah($p->total_biaya) }}</dd>
        </div>
    </dl>

    <div class="mt-4 flex flex-wrap gap-3">
        <a href="{{ route('pemesanan.status', $p) }}" class="btn btn-o btn-sm">Lihat Status &amp; Pembayaran</a>
        <a href="{{ $p->waUrl() }}" target="_blank" rel="noopener" class="btn btn-p btn-sm">💬 Konsultasi WhatsApp</a>
        @if ($p->testimoni)
            <span class="inline-flex items-center gap-2 text-xs text-charcoal/60">Testimoni: <x-badge :t="$p->testimoni->status_tampil" /></span>
        @elseif ($layakTestimoni ?? false)
            <a href="{{ route('testimoni', ['kode' => $p->kode]) }}" class="btn btn-p btn-sm border border-gold/40">✍️ Beri Testimoni</a>
        @endif
    </div>
    {{-- Arti status testimoni bagi pelanggan (Menunggu / Tampil / Disembunyikan). --}}
    @if ($p->testimoni)
        <p class="mt-3 text-xs text-charcoal/60 leading-relaxed">{{ $p->testimoni->keteranganPelanggan() }}</p>
    @endif
</article>
