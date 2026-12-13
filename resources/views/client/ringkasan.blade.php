@extends('layouts.public')
@section('title', "Ringkasan Pemesanan – Ike's Gallery")
@section('eyebrow', 'Pemesanan Tersimpan')
@section('judul', 'Ringkasan Pemesanan')
@section('sub', 'Simpan kode pemesanan Anda, lalu lanjutkan konsultasi bersama tim kami melalui WhatsApp.')
@section('content')
@php $row = fn($a, $b) => '<div class="flex justify-between gap-6 py-2.5 border-b border-gray-100 text-sm"><dt class="text-charcoal/60">' . $a . '</dt><dd class="text-right font-medium">' . $b . '</dd></div>';
    // Baris pendukung lokasi: patokan dan tautan peta di bawah alamat (dipakai bersama oleh alamat pemesan dan lokasi acara).
    $patokan = fn (?string $t) => $t ? '<span class="block text-xs font-normal text-charcoal/60">' . e($t) . '</span>' : '';
    $tautPeta = fn (?string $u) => $u ? '<a href="' . e($u) . '" target="_blank" rel="noopener" class="block text-xs font-normal text-burgundy underline">Lihat di peta</a>' : '';
@endphp
<section class="max-w-3xl mx-auto px-4 sm:px-6 py-16">
    <div class="card overflow-hidden">
        <div class="bg-burgundy text-white text-center px-6 py-8">
            <span class="inline-flex w-14 h-14 rounded-full border-2 border-gold items-center justify-center text-gold text-2xl mb-3">✓</span>
            <p class="font-serif text-2xl">Pemesanan Berhasil Disimpan</p>
            <p class="text-white/70 text-sm mt-1">Terima kasih, {{ $p->klien->nama }}. Tim kami akan segera menghubungi Anda.</p>
        </div>
        <div class="p-6 sm:p-10">
            <div class="text-center mb-8">
                <p class="text-xs uppercase tracking-[0.3em] text-gold-dark mb-2">Kode Pemesanan</p>
                <button type="button" id="copy" class="font-mono text-2xl sm:text-3xl font-semibold text-burgundy border-2 border-dashed border-gold rounded-xl px-6 py-3 hover:bg-gold/10 transition">{{ $p->kode }}</button>
                <p class="text-xs text-charcoal/50 mt-2" id="hint">Klik kode untuk menyalin. Kode dipakai untuk mengirim testimoni setelah acara.</p>
                <p class="text-xs text-charcoal/50 mt-1">Pantau status pesanan kapan saja lewat <a href="{{ route('akun') }}" class="text-burgundy underline">Akun Saya</a> atau menu <a href="{{ route('pemesanan.cek') }}" class="text-burgundy underline">Cek Pesanan</a>.</p>
            </div>
            @if ($p->menungguHarga())
                <div role="status" class="mb-6 rounded-xl border border-gold bg-ivory px-5 py-4">
                    <p class="text-xs font-semibold uppercase tracking-[0.2em] text-burgundy">Menunggu penetapan harga</p>
                    <p class="mt-1 text-sm text-charcoal/80">{{ \App\Models\Pemesanan::PESAN_MENUNGGU_HARGA }}</p>
                </div>
            @endif
            <dl>
                {!! $row('Status Pemesanan', e($p->status_pemesanan)) !!}
                {!! $row('Nama Pemesan', e($p->klien->nama)) !!}
                {!! $row('Kontak', e($p->klien->no_hp)) !!}
                {{-- Setiap layanan satu blok: nama × jumlah, lalu custom request-nya (format sama dengan halaman status, Akun Saya, dan admin). --}}
                <div class="flex justify-between gap-6 py-2.5 border-b border-gray-100 text-sm">
                    <dt class="text-charcoal/60">Layanan</dt>
                    <dd class="text-right font-medium">
                        @foreach ($p->detail as $d)
                            <span class="block mb-1.5 last:mb-0">
                                <span class="block">{{ $d->layanan?->nama ?? 'Layanan dihapus' }} × {{ $d->jumlah }}</span>
                                <span class="block text-xs font-normal text-charcoal/60">{{ rupiah($d->harga_satuan) }} × {{ $d->jumlah }}{{ $d->penyesuaian ? ' ' . $d->penyesuaianTeks() . ' (benefit)' : '' }} = {{ rupiah($d->subtotal) }}</span>
                                @if ($d->custom_request)<span class="block text-xs font-normal text-charcoal/60 whitespace-pre-line"><span class="font-medium">Custom request:</span> {{ $d->custom_request }}</span>@endif
                                @include('pemesanan._benefit', ['d' => $d, 'tandai' => $p->menungguHarga()])
                            </span>
                        @endforeach
                    </dd>
                </div>
                {!! $row('Tanggal Acara', e(tgl_long($p->tanggal_acara))) !!}
                @if ($p->klien->alamat || $p->klien->petaUrl()){!! $row('Alamat Pemesan', e($p->klien->alamat ?: '-') . $tautPeta($p->klien->petaUrl())) !!}@endif
                {!! $row('Lokasi Acara', e($p->lokasi_acara) . $patokan($p->lokasi_detail) . $tautPeta($p->petaUrl())) !!}
                {{-- Catatan umum hanya ada di pesanan lama; permintaan khusus kini per layanan (custom request di atas). --}}
                @if ($p->catatan){!! $row('Catatan', e($p->catatan)) !!}@endif
                @if ($p->diskon > 0){!! $row('Diskon', '− ' . e(rupiah($p->diskon))) !!}@endif
                <div class="flex justify-between items-center pt-4"><dt class="font-medium text-burgundy">{{ $p->menungguHarga() ? 'Estimasi Total (belum final)' : 'Estimasi Total' }}</dt><dd class="font-serif text-2xl text-burgundy">{{ rupiah($p->total_biaya) }}</dd></div>
            </dl>
            @if (session('baru'))
            <div id="auto-wa" class="mt-8 rounded-xl border border-gold/50 bg-gold/10 px-4 py-3 text-center text-sm text-burgundy">
                Membuka WhatsApp owner dalam <strong id="cd">3</strong> detik…
                <button type="button" id="batal" class="underline ml-2">Batalkan</button>
            </div>
            @endif
            <div class="flex flex-col sm:flex-row gap-3 mt-8">
                <a href="{{ $p->waUrl() }}" target="_blank" rel="noopener" class="btn btn-p flex-1 py-3.5 border border-gold/40">💬 Konsultasi via WhatsApp</a>
                <a href="{{ route('akun') }}" class="btn btn-o flex-1 py-3.5">Lihat Akun Saya</a>
            </div>
        </div>
    </div>
</section>
@endsection
@push('scripts')
@if (session('baru'))
<script>
(() => {
    let s = 3, batal = false;
    const cd = document.getElementById('cd'), box = document.getElementById('auto-wa');
    document.getElementById('batal').onclick = () => { batal = true; box.remove(); };
    const t = setInterval(() => {
        if (batal) return clearInterval(t);
        cd.textContent = --s;
        if (s <= 0) { clearInterval(t); window.location.href = @json($p->waUrl()); }
    }, 1000);
})();
</script>
@endif
<script>document.getElementById('copy').onclick = () => { navigator.clipboard && navigator.clipboard.writeText('{{ $p->kode }}'); document.getElementById('hint').textContent = 'Kode disalin ✓'; };</script>
@endpush
