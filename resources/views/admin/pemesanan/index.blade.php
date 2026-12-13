@extends('layouts.admin')
@section('judul', 'Daftar Pemesanan')
@section('content')
<form method="GET" class="flex flex-col md:flex-row gap-3 mb-5">
    <input name="q" value="{{ request('q') }}" type="search" class="inp md:max-w-sm" placeholder="Cari kode atau nama klien...">
    <select name="status" class="inp md:max-w-xs" onchange="this.form.submit()"><option value="">Semua Status</option>@foreach (['Menunggu Konfirmasi', 'Dikonfirmasi', 'Selesai', 'Dibatalkan'] as $s)<option @selected(request('status') === $s)>{{ $s }}</option>@endforeach</select>
    <select name="pembayaran" class="inp md:max-w-xs" onchange="this.form.submit()"><option value="">Semua Pembayaran</option>@foreach (['Belum Bayar', 'DP', 'Lunas'] as $s)<option @selected(request('pembayaran') === $s)>{{ $s }}</option>@endforeach</select>
    <select name="tagihan" class="inp md:max-w-xs" onchange="this.form.submit()"><option value="">Semua Tagihan</option><option value="terlambat" @selected(request('tagihan') === 'terlambat')>Jatuh Tempo Pelunasan</option></select>
    <select name="reschedule" class="inp md:max-w-xs" onchange="this.form.submit()"><option value="">Semua Reschedule</option><option value="menunggu" @selected(request('reschedule') === 'menunggu')>Pengajuan Reschedule Menunggu{{ $jumlahRescheduleMenunggu > 0 ? ' (' . $jumlahRescheduleMenunggu . ')' : '' }}</option></select>
    <button class="btn btn-p">Cari</button>
</form>
@if ($jumlahRescheduleMenunggu > 0 && request('reschedule') !== 'menunggu')
<a href="{{ route('admin.pemesanan.index', ['reschedule' => 'menunggu']) }}" class="mb-5 flex flex-wrap items-center gap-x-2 rounded-xl border border-gold/50 bg-ivory px-4 py-3 text-sm text-burgundy hover:border-gold">
    <span aria-hidden="true">📅</span><span><strong>{{ $jumlahRescheduleMenunggu }} pesanan</strong> punya pengajuan reschedule yang menunggu tanggapan.</span><span class="underline">Tinjau sekarang</span>
</a>
@endif
{{-- Kolom Kunci Jadwal = Pemesanan::statusKunci() (Soft-Lock / Menunggu DP + tenggat WIB vs Terkunci Konfirmasi); kolom Kuota Tanggal = keterisian tanggal_acara
     pesanan itu dari AturanPemesananService::ringkasanKuota() (terpakai dari kapasitas efektif, memperhitungkan kapasitas khusus admin). --}}
<div class="card overflow-hidden"><div class="overflow-x-auto"><table class="tbl"><thead><tr><th>Kode</th><th>Klien</th><th>Layanan</th><th>Tgl Acara</th><th>Kunci Jadwal</th><th>Kuota Tanggal</th><th>Total</th><th>Status</th><th>Pembayaran</th><th></th></tr></thead><tbody>
    @forelse ($daftar as $p)
        @php
            $kunci = $p->statusKunci();
            $kt = $kuotaTanggal[$p->tanggal_acara->toDateString()] ?? null;
        @endphp
        <tr><td class="font-mono text-xs">{{ $p->kode }}</td><td>{{ $p->klien->nama }}</td><td>{{ $p->detail->map(fn($d) => $d->layanan->nama . ' ×' . $d->jumlah)->implode(', ') }}</td><td>{{ tgl($p->tanggal_acara) }}@if ($p->reschedule_menunggu)<a href="{{ route('admin.pemesanan.show', $p) }}#pengajuan-reschedule" class="ml-1 inline-block text-[10px] font-semibold text-amber-800 border border-amber-300 rounded-full px-2 py-0.5 whitespace-nowrap" title="Ada pengajuan reschedule dari pelanggan yang belum ditanggapi">Reschedule menunggu</a>@endif</td>
            <td><span class="badge b-{{ $kunci['warna'] }} whitespace-nowrap" title="{{ $kunci['keterangan'] }}">{{ $kunci['label'] }}</span>@if ($kunci['tenggat'])<div class="mt-1 text-[11px] {{ $kunci['tenggat']->isFuture() ? 'text-charcoal/60' : 'text-red-700' }}">s.d. {{ $kunci['tenggat']->copy()->timezone('Asia/Jakarta')->translatedFormat('j M Y, H:i') }} WIB</div>@endif</td>
            <td class="whitespace-nowrap">@if ($kt)<a href="{{ route('admin.kapasitas.index', ['tanggal' => $p->tanggal_acara->toDateString()]) }}#form-kapasitas" class="text-xs hover:text-burgundy" title="Atur kapasitas tanggal ini"><span class="{{ $kt['sisa'] > 0 ? '' : 'font-semibold text-red-700' }}">{{ $kt['terpakai'] }} dari {{ $kt['maks'] }} slot</span>@if ($kt['sisa'] <= 0)<span class="ml-1 text-[10px] font-semibold text-red-700">{{ $kt['maks'] === 0 ? 'Ditutup' : 'Penuh' }}</span>@endif @if ($kt['khusus'])<span class="ml-1 text-[10px] font-semibold text-blue-800">Khusus</span>@endif</a>@else<span class="text-charcoal/40">-</span>@endif</td>
            <td>{{ rupiah($p->total_biaya) }}@if ($p->menungguHarga())<div class="mt-1 inline-block whitespace-nowrap rounded-full border border-gold bg-burgundy px-2 py-0.5 text-[10px] font-semibold text-gold">Perlu penawaran</div>@endif</td>
            <td><x-badge :t="$p->status_pemesanan" /></td><td><x-badge :t="$p->status_pembayaran" />@if ($p->sudahJatuhTempo())<span class="ml-1 inline-block text-[10px] font-semibold text-red-700 border border-red-300 rounded-full px-2 py-0.5" title="Batas pelunasan: {{ tgl($p->batasPelunasan()) }}">Jatuh tempo</span>@endif</td>
            <td class="text-right whitespace-nowrap"><a href="{{ route('admin.pemesanan.show', $p) }}" class="btn btn-o btn-sm">Detail</a> <a href="{{ route('admin.pemesanan.invoice', $p) }}" class="btn btn-o btn-sm">Invoice</a></td></tr>
    @empty<tr><td colspan="10" class="text-center text-charcoal/50 py-10">Tidak ada pemesanan yang cocok.</td></tr>@endforelse
</tbody></table></div></div>
<div class="mt-4">{{ $daftar->links() }}</div>
@endsection
