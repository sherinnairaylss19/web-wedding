@extends('layouts.public')
@section('title', "Katalog Layanan – Ike's Gallery")
@section('eyebrow', 'Katalog Layanan')
@section('judul', 'Paket Pilihan Kami')
@section('sub', 'Pilih paket wedding atau catering yang sesuai, lalu klik Pesan Sekarang. Anda akan diminta masuk atau mendaftar akun, kemudian langsung kembali ke paket yang dipilih.')
@section('content')
@php
    $pelanggan = Auth::guard('pelanggan')->user();
    $pesananDiskusi = null;

    if ($pelanggan) {
        $pesananDiskusi = \App\Models\Pemesanan::query()
            ->where('pelanggan_id', $pelanggan->id)
            ->latest('id')
            ->first();
    }

    $tujuanRequestLayanan = match (true) {
        $pelanggan && $pesananDiskusi => route('pemesanan.status', $pesananDiskusi) . '#diskusi-pesanan',
        $pelanggan => route('pemesanan.create'),
        default => route('akun') . '#diskusi-pesanan',
    };
@endphp
<section class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-16">
    <div class="flex flex-col md:flex-row gap-4 md:items-center md:justify-between mb-10">
        <div id="tabs" class="flex flex-wrap gap-3">
            @foreach (['all' => 'Semua Paket', 'Wedding' => 'Wedding', 'Catering' => 'Catering'] as $v => $l)
                <button data-v="{{ $v }}" class="tab {{ $loop->first ? 'tab-active' : '' }}">{{ $l }}</button>
            @endforeach
        </div>
        <input id="q" type="search" placeholder="Cari paket..." class="inp md:max-w-xs">
    </div>
    <div id="grid" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6">
        @foreach ($layanan as $p)<div data-kat="{{ $p->kategori }}" data-txt="{{ Str::lower(trim($p->nama . ' ' . $p->deskripsi . ' ' . implode(' ', $p->daftar_benefit))) }}"><x-package-card :p="$p" /></div>@endforeach
    </div>
    <p id="empty" class="hidden text-center text-charcoal/60 py-16">Paket yang Anda cari tidak ditemukan.</p>

    <div data-request-layanan class="mt-14 rounded-2xl bg-burgundy border border-gold/40 px-6 py-10 sm:px-10 text-center text-white shadow-lg">
        <p class="text-gold tracking-[0.3em] text-xs uppercase mb-3">Request Layanan</p>
        <h2 class="font-serif text-2xl sm:text-3xl text-gold">Butuh penyesuaian paket atau anggaran?</h2>
        <div class="gold-line mx-auto my-4"></div>
        <p class="max-w-xl mx-auto text-sm text-white/75 leading-relaxed">Sampaikan request atau penyesuaian kebutuhan acara Anda langsung melalui fitur diskusi pesanan di website. Tim kami akan membalas pada thread diskusi pesanan Anda.</p>
        <a href="{{ $tujuanRequestLayanan }}" class="inline-block mt-6 bg-gold hover:bg-gold-dark text-burgundy-dark font-semibold px-8 py-3 rounded-full transition shadow-md">Request Layanan</a>
    </div>
</section>
@endsection
@push('scripts')
<script>
let f = 'all', q = '';
function filter() {
    let n = 0;
    document.querySelectorAll('#grid > div').forEach(d => { const ok = (f === 'all' || d.dataset.kat === f) && d.dataset.txt.includes(q); d.classList.toggle('hidden', !ok); n += ok; });
    document.getElementById('empty').classList.toggle('hidden', n > 0);
}
document.getElementById('tabs').onclick = e => { const b = e.target.closest('[data-v]'); if (!b) return; f = b.dataset.v; document.querySelectorAll('#tabs .tab').forEach(x => x.classList.toggle('tab-active', x === b)); filter(); };
document.getElementById('q').oninput = e => { q = e.target.value.trim().toLowerCase(); filter(); };
</script>
@endpush