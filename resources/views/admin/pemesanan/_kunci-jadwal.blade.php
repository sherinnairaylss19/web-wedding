{{-- Status kunci jadwal + keterisian kuota tanggal acara (5B-admin), di detail pesanan. Dipasang oleh admin/pemesanan/show.blade.php.
     $kunci = Pemesanan::statusKunci() (label, warna, keterangan, tenggat); $rincianTanggal = KapasitasTanggalService::rincianTanggal().
     Tenggat soft-lock disimpan UTC dan ditampilkan dalam WIB. Semua nilai ditampilkan dengan {{ }} (ter-escape), termasuk catatan kapasitas dari admin. --}}
@php
    $r = $rincianTanggal;
    $tenggat = $kunci['tenggat'];
@endphp
<div id="kunci-jadwal" class="card overflow-hidden scroll-mt-28">
    <div class="px-6 py-4 border-b border-gold/20"><h2 class="font-serif text-lg text-burgundy">Kunci Jadwal &amp; Kuota Tanggal</h2></div>
    <div class="p-6 text-sm space-y-4">
        <div>
            <span class="badge b-{{ $kunci['warna'] }}">{{ $kunci['label'] }}</span>
            <p class="text-xs text-charcoal/70 mt-2">{{ $kunci['keterangan'] }}</p>
            @if ($tenggat)
                <dl class="mt-3 rounded-xl bg-ivory border border-gold/30 p-3 text-xs space-y-1">
                    <div class="flex justify-between gap-3"><dt class="text-charcoal/60">Tenggat bukti DP</dt><dd class="font-medium text-right">{{ $tenggat->copy()->timezone('Asia/Jakarta')->translatedFormat('l, j F Y, H:i') }} WIB</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-charcoal/60">{{ $tenggat->isFuture() ? 'Sisa waktu' : 'Terlewati' }}</dt><dd class="{{ $tenggat->isFuture() ? '' : 'text-red-700 font-semibold' }}">{{ $tenggat->diffForHumans() }}</dd></div>
                </dl>
            @endif
        </div>

        <div class="pt-4 border-t border-gray-100 space-y-2 text-xs">
            <div class="flex justify-between gap-3"><dt class="text-charcoal/60">Tanggal acara</dt><dd class="font-medium text-right">{{ tgl_long($r['tanggal']) }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-charcoal/60">Kapasitas tanggal</dt>
                <dd class="text-right">{{ $r['maks'] }} slot @if ($r['khusus'])<span class="badge b-blue">Khusus</span>@endif</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-charcoal/60">Keterisian kuota</dt>
                <dd class="font-medium text-right {{ $r['sisa'] > 0 ? '' : 'text-red-700' }}">{{ $r['terpakai'] }} dari {{ $r['maks'] }} slot terpakai</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-charcoal/60">Sisa</dt>
                <dd class="font-semibold text-right {{ $r['sisa'] > 0 ? 'text-burgundy' : 'text-red-700' }}">{{ $r['sisa'] > 0 ? $r['sisa'] . ' slot' : ($r['maks'] === 0 ? 'Ditutup' : 'Penuh') }}</dd></div>
            <p class="flex flex-wrap gap-x-4 gap-y-1 text-charcoal/60 pt-1">
                <span>Soft-Lock: <strong>{{ $r['soft_lock'] }}</strong></span>
                <span>Terkunci: <strong>{{ $r['terkunci'] }}</strong></span>
                @if ($r['lainnya'] > 0)<span>Tanpa tenggat: <strong>{{ $r['lainnya'] }}</strong></span>@endif
            </p>
            @if ($r['khusus'])
                <p class="text-charcoal/60">Kapasitas bawaan {{ $r['bawaan'] }} slot, diubah admin untuk tanggal ini.@if ($r['catatan']) Catatan: {{ $r['catatan'] }}@endif</p>
            @endif
            <a href="{{ route('admin.kapasitas.index', ['tanggal' => $r['tanggal']->toDateString()]) }}#form-kapasitas" class="inline-block font-medium text-burgundy underline">Atur kapasitas tanggal ini</a>
        </div>
    </div>
</div>
