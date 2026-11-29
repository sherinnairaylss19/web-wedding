@extends('layouts.public')
@section('title', "Akun Saya – Ike's Gallery")
@section('eyebrow', 'Akun Pelanggan')
@section('judul', 'Akun Saya')
@section('sub', 'Profil, pemesanan aktif, dan riwayat pesanan Anda di satu tempat.')
@section('content')
<section class="max-w-6xl mx-auto px-4 sm:px-6 py-16 grid lg:grid-cols-3 gap-8 items-start">

    {{-- Kolom kiri: profil dan menu cepat --}}
    <div class="space-y-6 lg:sticky lg:top-28">
        <div class="card p-6">
            <p class="text-gold-dark tracking-[0.3em] text-xs uppercase mb-4">Profil</p>
            <dl class="text-sm space-y-3">
                <div><dt class="text-xs text-charcoal/50">Nama</dt><dd class="font-medium text-burgundy">{{ $pelanggan->nama }}</dd></div>
                <div><dt class="text-xs text-charcoal/50">Nomor WhatsApp</dt>
                    <dd class="font-medium">
                        @if ($pelanggan->noHpTerformat()){{ $pelanggan->noHpTerformat() }}
                        @else<span class="text-charcoal/50 font-normal">Belum diisi. Isi pada form pemesanan.</span>@endif
                    </dd></div>
                <div><dt class="text-xs text-charcoal/50">Email</dt><dd class="font-medium break-all">{{ $pelanggan->email }}</dd></div>
            </dl>
        </div>

        <div class="card p-6 space-y-4">
            <p class="text-gold-dark tracking-[0.3em] text-xs uppercase">Menu Cepat</p>

            @if ($bisaPesan)
                <a href="{{ route('pemesanan.create') }}" class="btn btn-p w-full py-3 border border-gold/40">＋ Buat Pemesanan Baru</a>
            @else
                <div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs px-4 py-3" role="status">
                    Pemesanan baru belum dapat dibuat: akun Anda masih memiliki pemesanan aktif. Pemesanan baru dibuka kembali setelah pesanan tersebut selesai atau dibatalkan.
                </div>
            @endif

            <a href="{{ route('pemesanan.cek') }}" class="btn btn-o w-full py-3">Cek Pesanan</a>
            <a href="{{ route('testimoni.kirim') }}" class="btn btn-o w-full py-3">✍️ Kirim Testimoni</a>
            <a href="{{ route('testimoni') }}" class="block text-center text-xs text-burgundy underline">Lihat testimoni klien lain</a>
        </div>

        <div class="card p-6">
            <p class="text-gold-dark tracking-[0.3em] text-xs uppercase mb-3">Aturan Pemesanan</p>
            <ul class="text-xs text-charcoal/70 space-y-2 leading-relaxed">
                @if (config('ikes.pemesanan.satu_pemesanan_aktif'))
                    <li>✦ Satu akun hanya dapat memiliki <strong>1 pemesanan aktif</strong> (Menunggu Konfirmasi atau Dikonfirmasi) pada satu waktu.</li>
                @endif
                <li>✦ Tanggal acara dipilih H-{{ config('ikes.pemesanan.h_min') }} sampai H-{{ config('ikes.pemesanan.h_maks') }} dari hari ini (WIB).</li>
                <li>✦ Satu tanggal maksimal {{ config('ikes.pemesanan.maks_per_tanggal') }} pemesanan.</li>
                <li>✦ Satu pemesanan maksimal {{ config('ikes.pemesanan.maks_layanan') }} layanan berbeda.</li>
            </ul>
        </div>

        <form method="POST" action="{{ route('pelanggan.logout') }}">
            @csrf
            <button type="submit" class="w-full text-sm text-charcoal/60 hover:text-burgundy transition">Keluar dari akun</button>
        </form>
    </div>

    {{-- Kolom kanan: pesanan --}}
    <div class="lg:col-span-2 space-y-10">
        @if ($aktif->isEmpty() && $riwayat->isEmpty())
            <div class="card p-8 text-center">
                <p class="font-serif text-2xl text-burgundy mb-2">Belum ada pemesanan</p>
                <p class="text-sm text-charcoal/70 mb-6">Pilih paket wedding atau catering, lalu buat pemesanan pertama Anda.</p>
                <div class="flex flex-col sm:flex-row gap-3 justify-center">
                    <a href="{{ route('katalog') }}" class="btn btn-o">Lihat Katalog</a>
                    <a href="{{ route('pemesanan.create') }}" class="btn btn-p">Buat Pemesanan Baru</a>
                </div>
            </div>
        @endif

        @if ($aktif->isNotEmpty())
            <div>
                <h2 class="font-serif text-xl text-burgundy">Pemesanan Aktif</h2>
                <div class="h-px bg-gradient-to-r from-gold/60 to-transparent mt-2 mb-5"></div>
                <div class="space-y-5">
                    @foreach ($aktif as $p)@include('pelanggan._pesanan', ['p' => $p, 'layakTestimoni' => in_array($p->id, $idLayakTestimoni, true)])@endforeach
                </div>
            </div>
        @endif

        @if ($riwayat->isNotEmpty())
            <div>
                <h2 class="font-serif text-xl text-burgundy">Riwayat Pesanan</h2>
                <div class="h-px bg-gradient-to-r from-gold/60 to-transparent mt-2 mb-5"></div>
                <div class="space-y-5">
                    @foreach ($riwayat as $p)@include('pelanggan._pesanan', ['p' => $p, 'layakTestimoni' => in_array($p->id, $idLayakTestimoni, true)])@endforeach
                </div>
            </div>
        @endif
    </div>
</section>
@endsection
