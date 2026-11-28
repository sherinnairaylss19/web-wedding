@extends('layouts.public')
@section('title', "Status Pesanan {$p->kode} – Ike's Gallery")
@section('eyebrow', 'Status Pesanan')
@section('judul', 'Perkembangan Pesanan Anda')
@section('sub', 'Rincian dan status pesanan Anda. Perubahan pesanan dibicarakan lewat konsultasi WhatsApp bersama tim kami.')
@section('content')
@php
    $bayar = (int) $p->pembayaran->sum('nominal');
    $sisa = max(0, $p->total_biaya - $bayar);
    $kembali = (int) $p->pengembalian->sum('nominal');
    $baris = 'flex justify-between gap-6 py-2.5 border-b border-gray-100 text-sm';
@endphp
<section class="max-w-3xl mx-auto px-4 sm:px-6 py-16 space-y-6">
    <div class="card overflow-hidden">
        <div class="bg-burgundy text-white text-center px-6 py-8">
            <p class="text-xs uppercase tracking-[0.3em] text-gold mb-2">Kode Pemesanan</p>
            <p class="font-mono text-2xl sm:text-3xl font-semibold">{{ $p->kode }}</p>
            <div class="mt-4 flex flex-wrap justify-center gap-2"><x-badge :t="$p->status_pemesanan" /> <x-badge :t="$p->status_pembayaran" /></div>
        </div>
        <div class="p-6 sm:p-10">
            <dl>
                <div class="{{ $baris }}"><dt class="text-charcoal/60">Nama Pemesan</dt><dd class="text-right font-medium">{{ $p->klien->nama }}</dd></div>
                @if ($p->klien->alamat || $p->klien->petaUrl())
                    <div class="{{ $baris }}">
                        <dt class="text-charcoal/60">Alamat Pemesan</dt>
                        <dd class="text-right font-medium">
                            {{ $p->klien->alamat ?: '-' }}
                            @if ($p->klien->petaUrl())<a href="{{ $p->klien->petaUrl() }}" target="_blank" rel="noopener" class="block text-xs font-normal text-burgundy underline">Lihat di peta</a>@endif
                        </dd>
                    </div>
                @endif
                <div class="{{ $baris }}">
                    <dt class="text-charcoal/60">Layanan</dt>
                    <dd class="text-right font-medium">
                        @foreach ($p->detail as $d)
                            <span class="block mb-1.5 last:mb-0">
                                <span class="block">{{ $d->layanan?->nama ?? 'Layanan dihapus' }} × {{ $d->jumlah }}</span>
                                @if ($d->custom_request)
                                    <span class="block text-xs font-normal text-charcoal/60 whitespace-pre-line"><span class="font-medium">Custom request:</span> {{ $d->custom_request }}</span>
                                @endif
                            </span>
                        @endforeach
                    </dd>
                </div>
                <div class="{{ $baris }}"><dt class="text-charcoal/60">Tanggal Acara</dt><dd class="text-right font-medium">{{ tgl_long($p->tanggal_acara) }}</dd></div>
                <div class="{{ $baris }}">
                    <dt class="text-charcoal/60">Lokasi Acara</dt>
                    <dd class="text-right font-medium">
                        {{ $p->lokasi_acara }}
                        @if ($p->lokasi_detail)<span class="block text-xs font-normal text-charcoal/60">{{ $p->lokasi_detail }}</span>@endif
                        @if ($p->petaUrl())<a href="{{ $p->petaUrl() }}" target="_blank" rel="noopener" class="block text-xs font-normal text-burgundy underline">Lihat di peta</a>@endif
                    </dd>
                </div>
                {{-- Catatan umum hanya ada di pesanan lama; pesanan baru memakai custom request per layanan. --}}
                @if ($p->catatan)<div class="{{ $baris }}"><dt class="text-charcoal/60">Catatan</dt><dd class="text-right whitespace-pre-line">{{ $p->catatan }}</dd></div>@endif
                @if ($p->diskon > 0)<div class="{{ $baris }}"><dt class="text-charcoal/60">Diskon</dt><dd class="text-right font-medium">− {{ rupiah($p->diskon) }}</dd></div>@endif
                <div class="{{ $baris }}"><dt class="text-charcoal/60">Total Biaya</dt><dd class="text-right font-medium">{{ rupiah($p->total_biaya) }}</dd></div>
                <div class="{{ $baris }}"><dt class="text-charcoal/60">Sudah Dibayar</dt><dd class="text-right font-medium text-green-700">{{ rupiah($bayar) }}</dd></div>
                <div class="flex justify-between items-center pt-4"><dt class="font-medium text-burgundy">Sisa Tagihan</dt><dd class="font-serif text-2xl text-burgundy">{{ rupiah($sisa) }}</dd></div>
            </dl>
            @if ($p->status_pemesanan === 'Dibatalkan')
                @if ($bayar > 0)<p class="mt-5 rounded-xl bg-ivory border border-gold/30 p-4 text-xs text-charcoal/70">Pesanan ini dibatalkan. Dana yang sudah dikembalikan kepada Anda: <strong class="text-burgundy">{{ rupiah($kembali) }}</strong>. Untuk pertanyaan seputar pengembalian dana, silakan hubungi kami lewat WhatsApp.</p>@endif
            @elseif ($sisa > 0)
                <div class="mt-5 rounded-xl bg-ivory border border-gold/30 p-4 text-xs space-y-1.5">
                    <div class="flex justify-between gap-4"><span class="text-charcoal/60">DP ({{ config('ikes.dp_persen') }}%)</span><span>{{ rupiah($p->dpTarget()) }}@if ($bayar > 0 && $bayar >= $p->dpTarget()) <span class="text-green-700">✓ terpenuhi</span>@endif</span></div>
                    <div class="flex justify-between gap-4"><span class="text-charcoal/60">Batas pelunasan</span><span class="{{ $p->sudahJatuhTempo() ? 'text-red-700 font-semibold' : '' }}">{{ tgl($p->batasPelunasan()) }}@if ($p->sudahJatuhTempo()) · sudah jatuh tempo @endif</span></div>
                </div>
            @endif
        </div>
    </div>

    @if ($p->pembayaran->isNotEmpty())
    <div class="card overflow-hidden">
        <div class="px-6 py-4 border-b border-gold/20"><h2 class="font-serif text-lg text-burgundy">Riwayat Pembayaran</h2></div>
        <div class="overflow-x-auto"><table class="tbl"><thead><tr><th>Tanggal</th><th>Jenis</th><th>Metode</th><th class="text-right">Nominal</th></tr></thead><tbody>
            @foreach ($p->pembayaran as $x)<tr><td>{{ tgl($x->tanggal_bayar) }}</td><td>{{ $x->jenis_pembayaran }}</td><td>{{ $x->metode_bayar }}@if ($x->kanal) <span class="text-xs text-charcoal/60">({{ $x->kanal }})</span>@endif</td><td class="text-right">{{ rupiah($x->nominal) }}</td></tr>@endforeach
        </tbody></table></div>
    </div>
    @endif

    @if ($p->reschedule->isNotEmpty())
    <div class="card overflow-hidden">
        <div class="px-6 py-4 border-b border-gold/20"><h2 class="font-serif text-lg text-burgundy">Perubahan Tanggal Acara</h2></div>
        <div class="overflow-x-auto"><table class="tbl"><thead><tr><th>Diubah</th><th>Tanggal Lama</th><th>Tanggal Baru</th><th>Alasan</th></tr></thead><tbody>
            @foreach ($p->reschedule as $x)<tr><td>{{ tgl($x->created_at) }}</td><td>{{ tgl($x->tanggal_lama) }}</td><td>{{ tgl($x->tanggal_baru) }}</td><td>{{ $x->alasan }}</td></tr>@endforeach
        </tbody></table></div>
    </div>
    @endif

    {{-- Perubahan pesanan tidak dilakukan sendiri oleh pelanggan: ia memengaruhi jadwal, ketersediaan, dan tagihan, jadi
         dikonsultasikan dengan owner. Setiap tombol membuka WhatsApp dengan pesan berisi kode, nama pemesan, dan tanggal acara. --}}
    <div class="card p-6 sm:p-8">
        <h2 class="font-serif text-lg text-burgundy">Ingin Mengubah Pesanan?</h2>
        @if ($p->masihBerjalan())
            <p class="text-sm text-charcoal/70 mt-2 leading-relaxed">Perubahan paket, tanggal, lokasi, atau rincian tidak dapat dilakukan langsung dari halaman ini. Konsultasikan dengan tim kami lewat WhatsApp; pesan akan terisi otomatis dengan kode pesanan, nama pemesan, dan tanggal acara.</p>
            <div class="mt-4 grid sm:grid-cols-2 gap-3">
                @foreach (\App\Models\Pemesanan::JENIS_PERUBAHAN as $jenis => $label)
                    <a href="{{ $p->waUbahUrl($jenis) }}" target="_blank" rel="noopener" class="btn btn-o py-3 text-sm">💬 {{ $label }}</a>
                @endforeach
            </div>
        @else
            <p class="text-sm text-charcoal/70 mt-2 leading-relaxed">Pesanan ini sudah {{ $p->status_pemesanan === 'Dibatalkan' ? 'dibatalkan' : 'selesai' }} sehingga tidak dapat diubah. Untuk pertanyaan lain, hubungi kami lewat WhatsApp.</p>
        @endif
    </div>

    <div class="flex flex-col sm:flex-row gap-3">
        <a href="{{ $p->waTanyaUrl() }}" target="_blank" rel="noopener" class="btn btn-p flex-1 py-3.5 border border-gold/40">💬 Tanya via WhatsApp</a>
        @if ($p->status_pemesanan === 'Selesai' && ! $p->testimoni)
            <a href="{{ route('testimoni', ['kode' => $p->kode]) }}" class="btn btn-o flex-1 py-3.5">✍️ Kirim Testimoni</a>
        @endif
        <a href="{{ route('pemesanan.cek') }}" class="btn btn-o flex-1 py-3.5">Semua Pesanan Saya</a>
    </div>
</section>
@endsection
