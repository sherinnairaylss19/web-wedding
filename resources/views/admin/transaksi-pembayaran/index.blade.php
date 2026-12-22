@extends('layouts.admin')
@section('title', 'Transaksi VA')
@section('judul', 'Transaksi Virtual Account')
@section('content')
@use('App\Models\TransaksiPembayaran', 'TP')
@php
    $wib = fn ($waktu) => $waktu ? $waktu->copy()->timezone('Asia/Jakarta')->format('d-m-Y H:i') . ' WIB' : '-';
    $jumlahTinjau = (int) ($jumlah[TP::PERLU_DITINJAU] ?? 0);
    $jumlahSemua = array_sum($jumlah);
    $tab = fn (string $nilai, string $label, int $n) => '<a href="' . e(route('admin.transaksi-pembayaran.index', array_filter(['status' => $nilai, 'q' => $cari]))) . '" class="px-3.5 py-1.5 rounded-full text-xs font-medium border transition '
        . ($status === $nilai ? 'bg-burgundy text-white border-burgundy' : 'bg-white text-charcoal/70 border-gold/30 hover:border-gold') . '">' . e($label) . ' <span class="opacity-70">(' . $n . ')</span></a>';
@endphp

<p class="text-sm text-charcoal/60 max-w-3xl mb-5">Tagihan Virtual Account otomatis dari gateway. Dana yang sudah masuk tetapi tidak dapat diterima otomatis (nominal berbeda, pesanan dibatalkan, VA sudah kedaluwarsa, dan sebagainya) tertahan di status <strong>Perlu Ditinjau</strong> sampai Anda memutuskan: catat sebagai pembayaran, atau tandai sudah dikembalikan ke pelanggan.</p>

@if ($jumlahTinjau > 0 && $status !== TP::PERLU_DITINJAU)
    <div class="mb-5 rounded-xl border border-gold bg-ivory px-5 py-3 text-sm text-burgundy">
        <strong>{{ $jumlahTinjau }}</strong> transaksi menunggu keputusan Anda.
        <a href="{{ route('admin.transaksi-pembayaran.index') }}" class="underline underline-offset-4">Tinjau sekarang</a>
    </div>
@endif

<div class="flex flex-wrap items-center gap-2 mb-5">
    {!! $tab(TP::PERLU_DITINJAU, 'Perlu Ditinjau', $jumlahTinjau) !!}
    {!! $tab(TP::MENUNGGU, 'Menunggu', (int) ($jumlah[TP::MENUNGGU] ?? 0)) !!}
    {!! $tab(TP::DIBAYAR, 'Dibayar', (int) ($jumlah[TP::DIBAYAR] ?? 0)) !!}
    {!! $tab(TP::DIKEMBALIKAN, 'Dikembalikan', (int) ($jumlah[TP::DIKEMBALIKAN] ?? 0)) !!}
    {!! $tab(TP::KEDALUWARSA, 'Kedaluwarsa', (int) ($jumlah[TP::KEDALUWARSA] ?? 0)) !!}
    {!! $tab(TP::DIBATALKAN, 'Dibatalkan', (int) ($jumlah[TP::DIBATALKAN] ?? 0)) !!}
    {!! $tab('semua', 'Semua', $jumlahSemua) !!}
    <form method="GET" action="{{ route('admin.transaksi-pembayaran.index') }}" class="ml-auto flex gap-2">
        <input type="hidden" name="status" value="{{ $status }}">
        <input name="q" value="{{ $cari }}" placeholder="Cari kode pesanan, nama, order, atau nomor VA" class="inp !py-1.5 text-sm w-72 max-w-full" aria-label="Cari transaksi">
        <button class="btn btn-o btn-sm">Cari</button>
    </form>
</div>

@if ($daftar->isEmpty())
    <div class="card p-10 text-center text-charcoal/60">
        @if ($status === TP::PERLU_DITINJAU && $cari === '')
            Tidak ada transaksi yang perlu ditinjau. 🎉
        @else
            Tidak ada transaksi yang cocok dengan filter ini.
        @endif
    </div>
@else
<div class="card overflow-hidden"><div class="overflow-x-auto"><table class="tbl"><thead><tr>
    <th>Pesanan</th><th>Virtual Account</th><th>Jenis</th><th class="text-right">Nominal</th><th>Dana masuk</th><th>Status</th><th>Keterangan</th><th></th>
</tr></thead><tbody>
@foreach ($daftar as $t)
    @php
        $ps = $t->pemesanan;
        $tinjau = $t->status === TP::PERLU_DITINJAU;
        $alasanTolak = $alasanTidakBisaTerima[$t->id] ?? null;
    @endphp
    <tr>
        <td>
            @if ($ps)
                <a href="{{ route('admin.pemesanan.show', $ps) }}" class="font-mono text-sm font-semibold text-burgundy underline underline-offset-4">{{ $ps->kode }}</a>
                <span class="block text-xs text-charcoal/60">{{ $ps->klien?->nama ?? '-' }}</span>
                @if ($ps->trashed())<span class="block text-[11px] text-red-700">pesanan dihapus</span>@elseif ($ps->status_pemesanan === 'Dibatalkan')<span class="block text-[11px] text-red-700">pesanan dibatalkan</span>@endif
            @else
                <span class="text-charcoal/50">-</span>
            @endif
        </td>
        <td class="whitespace-nowrap">
            <span class="block text-xs font-semibold uppercase tracking-wider text-gold-dark">{{ $t->bank }}</span>
            <span class="block font-mono text-xs">{{ $t->nomor_va ?? '-' }}</span>
            <span class="block text-[11px] text-charcoal/50">{{ $t->order_id }}</span>
        </td>
        <td>{{ $t->jenis }}</td>
        <td class="text-right whitespace-nowrap font-medium">{{ rupiah($t->nominal) }}</td>
        <td class="whitespace-nowrap text-xs">{{ $t->dibayar_pada ? $wib($t->dibayar_pada) : '-' }}</td>
        <td><x-badge :t="$t->status" /></td>
        <td class="text-xs text-charcoal/70 max-w-xs">
            @if ($tinjau)
                <p class="whitespace-pre-line"><span class="text-charcoal/50">Alasan ditahan:</span> {{ $t->catatan_tinjau ?: '-' }}</p>
                @if ($alasanTolak)<p class="mt-1 text-amber-800">{{ $alasanTolak }}</p>@endif
            @elseif ($t->ditinjau_oleh)
                <p>{{ $t->status === TP::DIKEMBALIKAN ? 'Ditandai dikembalikan' : 'Diterima manual' }} oleh {{ $t->peninjau?->nama ?? 'admin' }} · {{ $wib($t->ditinjau_pada) }}</p>
                @if ($t->tanggal_dikembalikan)<p>Dikembalikan pada {{ tgl($t->tanggal_dikembalikan) }}</p>@endif
                @if ($t->catatan_keputusan)<p class="whitespace-pre-line"><span class="text-charcoal/50">Catatan:</span> {{ $t->catatan_keputusan }}</p>@endif
            @elseif ($t->status === TP::MENUNGGU)
                <p>Bayar sebelum {{ $wib($t->kedaluwarsa_pada) }}</p>
            @else
                <span class="text-charcoal/40">-</span>
            @endif
        </td>
        <td class="text-right whitespace-nowrap">
            @if ($tinjau)
                <button type="button" class="btn btn-p btn-sm js-terima" @disabled($alasanTolak !== null) @if ($alasanTolak) title="{{ $alasanTolak }}" @endif
                    data-url="{{ route('admin.transaksi-pembayaran.terima', $t) }}"
                    data-info="{{ ($ps?->kode ?? '-') . ' · ' . $t->order_id . ' · ' . rupiah($t->nominal) }}">Terima manual</button>
                <button type="button" class="btn btn-o btn-sm js-kembali"
                    data-url="{{ route('admin.transaksi-pembayaran.dikembalikan', $t) }}"
                    data-info="{{ ($ps?->kode ?? '-') . ' · ' . $t->order_id . ' · ' . rupiah($t->nominal) }}"
                    data-min="{{ $t->dibayar_pada ? $t->dibayar_pada->copy()->timezone('Asia/Jakarta')->toDateString() : '' }}">Tandai dikembalikan</button>
            @endif
        </td>
    </tr>
@endforeach
</tbody></table></div></div>
<div class="mt-5">{{ $daftar->links() }}</div>
@endif

{{-- Terima manual: dana dicatat sebagai pembayaran (kanal VA Dinamis) atas nama admin yang memutuskan. --}}
<div id="mTerima" class="modal"><div class="bg-white rounded-2xl w-full max-w-md p-6 sm:p-8 relative my-8 border-t-4 border-gold">
    <button type="button" data-close class="absolute top-4 right-5 text-2xl text-charcoal/40 hover:text-burgundy" aria-label="Tutup">×</button>
    <h3 class="font-serif text-2xl text-burgundy mb-2">Terima sebagai pembayaran</h3>
    <p id="infoTerima" class="text-sm font-medium text-charcoal/80 mb-3"></p>
    <p class="text-xs text-charcoal/60 mb-4 leading-relaxed">Dana dicatat sebagai pembayaran pesanan ini, status pembayaran dihitung ulang, dan pelanggan diberi tahu. VA lain pesanan ini yang masih menunggu ikut ditutup. Keputusan ini final.</p>
    <form id="fTerima" method="POST" action="" class="space-y-4">@csrf
        <div><label class="lbl" for="catatanTerima">Catatan <span class="text-charcoal/40 font-normal">(opsional)</span></label>
            <input id="catatanTerima" name="catatan" maxlength="255" class="inp" placeholder="Contoh: nominal sesuai setelah dicek mutasi bank"></div>
        <button class="btn btn-p w-full py-3">Catat sebagai pembayaran</button>
    </form></div></div>

{{-- Tandai dikembalikan: hanya pencatatan. Pengembaliannya sendiri dilakukan admin di luar aplikasi (bank atau dashboard gateway). --}}
<div id="mKembali" class="modal"><div class="bg-white rounded-2xl w-full max-w-md p-6 sm:p-8 relative my-8 border-t-4 border-gold">
    <button type="button" data-close class="absolute top-4 right-5 text-2xl text-charcoal/40 hover:text-burgundy" aria-label="Tutup">×</button>
    <h3 class="font-serif text-2xl text-burgundy mb-2">Tandai dana dikembalikan</h3>
    <p id="infoKembali" class="text-sm font-medium text-charcoal/80 mb-3"></p>
    <p class="text-xs text-charcoal/60 mb-4 leading-relaxed">Ini hanya mencatat bahwa dana sudah Anda kembalikan ke pelanggan <strong>di luar aplikasi</strong>. Dana ini tidak pernah dihitung sebagai pemasukan, jadi laporan keuangan tidak berubah. Keputusan ini final.</p>
    <form id="fKembali" method="POST" action="" class="space-y-4">@csrf
        <div><label class="lbl" for="tglKembali">Tanggal dikembalikan <span class="text-red-600">*</span></label>
            <input id="tglKembali" name="tanggal_dikembalikan" type="date" max="{{ now('Asia/Jakarta')->toDateString() }}" value="{{ now('Asia/Jakarta')->toDateString() }}" class="inp" required></div>
        <div><label class="lbl" for="catatanKembali">Catatan / referensi pengembalian <span class="text-red-600">*</span></label>
            <input id="catatanKembali" name="catatan" minlength="5" maxlength="255" class="inp" required placeholder="Contoh: transfer BCA ke a.n. Rina, ref 123456"></div>
        <button class="btn btn-p w-full py-3">Tandai sudah dikembalikan</button>
    </form></div></div>
@endsection
@push('scripts')
<script>
(() => {
    document.querySelectorAll('.js-terima').forEach(b => b.addEventListener('click', () => {
        if (b.disabled) return;
        document.getElementById('fTerima').action = b.dataset.url;
        document.getElementById('infoTerima').textContent = b.dataset.info;
        openModal('mTerima');
    }));
    document.querySelectorAll('.js-kembali').forEach(b => b.addEventListener('click', () => {
        document.getElementById('fKembali').action = b.dataset.url;
        document.getElementById('infoKembali').textContent = b.dataset.info;
        document.getElementById('tglKembali').min = b.dataset.min || '';
        openModal('mKembali');
    }));
})();
</script>
@endpush
