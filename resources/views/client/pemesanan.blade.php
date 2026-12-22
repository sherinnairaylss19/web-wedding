@extends('layouts.public')
@section('title', "Form Pemesanan – Ike's Gallery")
@section('eyebrow', 'Akun Pelanggan')
@section('judul', 'Pemesanan & Konsultasi')
@section('sub', 'Isi data pemesan dan detail acara. Setelah tersimpan, Anda bisa langsung berkonsultasi lewat WhatsApp.')
@section('content')
@php
    $field = fn ($n) => $errors->has($n) ? 'border-red-500' : '';
    $maksPerTanggal = (int) config('ikes.pemesanan.maks_per_tanggal');
    // Konfigurasi peta dihitung di sini (bukan di dalam @json): kurung bersarang di direktif @json membuat Blade salah mengurai.
    // URL relatif agar tetap sama-origin walau APP_URL berbeda dari alamat yang dibuka di browser.
    $petaCfg = [
        'cariUrl' => route('peta.cari', [], false),
        'alamatUrl' => route('peta.alamat', [], false),
        'geocoder' => (bool) config('ikes.geocoder.aktif'),
        'langsungUrl' => config('ikes.geocoder.url'),          // cadangan bila server gagal menghubungi Nominatim
        'pusat' => config('ikes.map'),
    ];
    // Baris layanan: nilai lama (old) dengan indeks aslinya, agar pesan error items.{i}.* tetap cocok; atau satu baris awal.
    $awal = old('items');
    $awal = is_array($awal) && $awal ? $awal : [['layanan_id' => $dipilih, 'jumlah' => 1]];
    $indeksBerikut = max(array_map('intval', array_keys($awal))) + 1;
    // Konfigurasi benefit dan pratinjau harga untuk public/js/pemesanan-layanan.js.
    $pemesananCfg = [
        'url' => route('pemesanan.kalkulasi', [], false),
        'maksBenefit' => \App\Models\Layanan::MAKS_BENEFIT,
        'maksPanjang' => \App\Models\Layanan::MAKS_PANJANG_BENEFIT,
        'katalog' => $layanan->mapWithKeys(fn ($l) => [$l->id => $l->daftar_benefit]),
        'addon' => \App\Models\ItemTambahan::aktif()->urut()->get(['id', 'nama', 'harga', 'satuan', 'kategori']),
    ];
    $namaTanggalPenuh = collect($tanggalPenuh)->map(fn ($t) => tgl($t))->implode(', ');
    // Ketersediaan per tanggal yang sudah punya pesanan: sisa slot = kapasitas harian - kuota terpakai (tanggal tanpa pesanan masih kosong penuh).
    // Kapasitas khusus per tanggal dari admin (['Y-m-d' => maks]; 0 = ditutup) menggantikan kapasitas bawaan pada tanggal itu, dan tanggal
    // dengan kapasitas khusus ikut tampil walau belum ada pesanan.
    $kapasitasKhusus = $kapasitasKhusus ?? [];
    $ketersediaan = collect($kuotaTerpakai)->union(collect($kapasitasKhusus)->map(fn () => 0))->sortKeys()
        ->map(function ($n, $t) use ($kapasitasKhusus, $maksPerTanggal) {
            $maks = (int) ($kapasitasKhusus[$t] ?? $maksPerTanggal);

            return ['tgl' => $t, 'maks' => $maks, 'sisa' => max(0, $maks - (int) $n)];
        })->values();
@endphp
<section class="max-w-6xl mx-auto px-4 sm:px-6 py-16 grid lg:grid-cols-3 gap-8 items-start">
    {{-- Banner aturan pemesanan: di paling atas agar terbaca sebelum mengisi form (di HP, sidebar baru muncul setelah form). --}}
    <div class="lg:col-span-3 rounded-2xl border border-gold/60 bg-burgundy text-white p-5 sm:p-6 shadow-lg shadow-burgundy/20" role="note" aria-labelledby="judulAturan">
        <p id="judulAturan" class="text-gold tracking-[0.3em] text-xs uppercase mb-3">Aturan Pemesanan</p>
        <ul class="grid md:grid-cols-2 gap-x-8 gap-y-2.5 text-sm text-white/80 leading-relaxed">
            <li>✦ Tanggal acara paling cepat <strong class="text-gold font-semibold">{{ tgl_long($jendela[0]) }}</strong> (H-{{ config('ikes.pemesanan.h_min') }}) dan paling lambat <strong class="text-gold font-semibold">{{ tgl_long($jendela[1]) }}</strong> (H-{{ config('ikes.pemesanan.h_maks') }}), dihitung menurut WIB.</li>
            <li>✦ Satu tanggal maksimal <strong class="text-gold font-semibold">{{ $maksPerTanggal }} pemesanan</strong>.@if ($namaTanggalPenuh) Tanggal yang sudah penuh: {{ $namaTanggalPenuh }}.@endif</li>
            @if ($softLockJam > 0)
                <li>✦ Setelah pemesanan disimpan, slot tanggal dikunci sementara selama <strong class="text-gold font-semibold">{{ $softLockJam }} jam</strong>. Kirim bukti pembayaran DP sebelum batas waktu; bila terlewati tanpa pembayaran, pesanan dibatalkan otomatis dan slot dilepas.</li>
            @endif
            <li>✦ Satu pemesanan boleh berisi <strong class="text-gold font-semibold">beberapa layanan Catering</strong> dan maksimal <strong class="text-gold font-semibold">1 paket Wedding</strong>; custom request ditulis pada masing-masing layanan.</li>
            @if (config('ikes.pemesanan.satu_pemesanan_aktif'))
                <li>✦ Satu akun hanya dapat memiliki <strong class="text-gold font-semibold">1 pemesanan aktif</strong> (Menunggu Konfirmasi atau Dikonfirmasi) pada satu waktu.</li>
            @endif
        </ul>
    </div>

    <form method="POST" action="{{ route('pemesanan.store') }}" class="lg:col-span-2 card p-6 sm:p-10 space-y-6">
        @csrf
        @if ($pesananAktif)
            <div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs px-4 py-3" role="alert">Anda masih memiliki pemesanan aktif (<span class="font-mono">{{ $pesananAktif->kode }}</span>). Satu akun hanya dapat memiliki satu pemesanan aktif, jadi pemesanan baru akan ditolak hingga pesanan tersebut selesai atau dibatalkan. <a href="{{ route('akun') }}" class="underline font-medium">Lihat di Akun Saya</a>.</div>
        @endif
        @error('pemesanan')<div class="rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs px-4 py-3" role="alert">{{ $message }}</div>@enderror

        <div><h2 class="font-serif text-xl text-burgundy">Data Pemesan</h2><div class="h-px bg-gradient-to-r from-gold/60 to-transparent mt-2"></div></div>
        <div class="grid sm:grid-cols-2 gap-5">
            <div><label class="lbl" for="nama">Nama Lengkap <span class="text-red-600">*</span></label><input id="nama" name="nama" value="{{ old('nama', $pelanggan->nama) }}" class="inp {{ $field('nama') }}" placeholder="Contoh: Ayu Pratiwi">@error('nama')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror</div>
            <div><label class="lbl" for="no_hp">Nomor WhatsApp <span class="text-red-600">*</span></label><input id="no_hp" name="no_hp" value="{{ old('no_hp', $pelanggan->no_hp) }}" class="inp {{ $field('no_hp') }}" placeholder="08xx-xxxx-xxxx">@error('no_hp')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror</div>
        </div>
        <div>
            <label class="lbl" for="alamat">Alamat Anda <span class="text-charcoal/40 font-normal">(opsional)</span></label>
            <textarea id="alamat" name="alamat" rows="2" maxlength="255" class="inp resize-none {{ $field('alamat') }}" placeholder="Alamat tempat tinggal Anda">{{ old('alamat') }}</textarea>
            @error('alamat')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
        </div>
        @include('client._peta-picker', [
            'prefix' => 'alamat', 'mode' => 'alamat', 'utama' => '#alamat', 'detail' => null,
            'judul' => 'Titik alamat Anda (opsional)',
            'petunjuk' => 'Cari alamat Anda atau klik peta untuk menandai titiknya. Kolom alamat di atas terisi otomatis dan tetap bisa Anda ubah.',
        ])

        <div class="pt-2"><h2 class="font-serif text-xl text-burgundy">Detail Acara</h2><div class="h-px bg-gradient-to-r from-gold/60 to-transparent mt-2"></div></div>

        <div>
            <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                <label class="lbl !mb-0">Layanan <span class="text-red-600">*</span></label>
                <button type="button" id="bukaKatalog" class="btn btn-sm btn-o" aria-haspopup="dialog" aria-controls="dlgKatalog">Lihat Semua Layanan &amp; Harga</button>
            </div>
            <div id="errLayanan" class="rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs px-4 py-3 mb-3" role="alert" @unless ($errors->has('items')) hidden @endunless>{{ $errors->first('items') }}</div>
            <div id="rows" class="space-y-3" data-maks="{{ \App\Http\Requests\StorePemesananRequest::MAKS_BARIS }}" data-next="{{ $indeksBerikut }}">
                @foreach ($awal as $i => $it)
                    @include('client._baris-layanan', ['i' => $i, 'it' => is_array($it) ? $it : [], 'layanan' => $layanan])
                @endforeach
            </div>
            <template id="tplRow">@include('client._baris-layanan', ['i' => '__I__', 'it' => [], 'layanan' => $layanan])</template>
            <button type="button" id="addRow" class="mt-3 text-sm font-medium text-burgundy hover:text-gold-dark transition">＋ Tambah layanan lain</button>
            <p class="text-[11px] text-charcoal/50 mt-2">Anda boleh memilih beberapa layanan Catering sekaligus. Hanya boleh 1 paket Wedding per pemesanan (jumlah 1). Layanan yang sama tidak bisa dipilih dua kali. Untuk Catering, isi jumlah porsi atau box. Tulis permintaan khusus pada kolom custom request di setiap layanan. Benefit boleh diubah dan harga menyesuaikan otomatis menurut katalog; item di luar katalog perlu penawaran harga dari admin.</p>
        </div>

        <div class="grid sm:grid-cols-2 gap-5">
            <div>
                <label class="lbl" for="tanggal_acara">Tanggal Acara <span class="text-red-600">*</span></label>
                <input id="tanggal_acara" name="tanggal_acara" type="date" min="{{ $jendela[0]->toDateString() }}" max="{{ $jendela[1]->toDateString() }}" value="{{ old('tanggal_acara') }}" class="inp {{ $field('tanggal_acara') }}">
                @error('tanggal_acara')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
                <p id="tglPenuh" class="hidden text-xs text-red-600 mt-1" role="alert"></p>
                <p id="tglSisa" class="hidden text-xs font-medium text-burgundy mt-1" aria-live="polite"></p>
                @if ($ketersediaan->isNotEmpty())
                    <details id="ketersediaan-tanggal" class="mt-2 rounded-xl border border-gold/30 bg-ivory px-3 py-2 text-xs">
                        <summary class="cursor-pointer font-medium text-burgundy">Lihat ketersediaan tanggal</summary>
                        <ul class="mt-2 grid gap-1 max-h-40 overflow-y-auto text-charcoal/70">
                            @foreach ($ketersediaan as $k)
                                <li class="flex justify-between gap-3"><span>{{ tgl($k['tgl']) }}</span>@if ($k['sisa'] <= 0)<span class="font-semibold text-red-700">{{ $k['maks'] === 0 ? 'Ditutup' : 'Penuh' }}</span>@else<span class="text-burgundy">Sisa {{ $k['sisa'] }} dari {{ $k['maks'] }} slot</span>@endif</li>
                            @endforeach
                        </ul>
                        <p class="mt-2 text-[11px] text-charcoal/50">Tanggal yang tidak tercantum masih kosong. Slot pesanan yang belum dibayar dapat dilepas otomatis bila melewati batas waktu pembayaran.</p>
                    </details>
                @endif
                <p class="text-[11px] text-charcoal/50 mt-1">Pilih antara {{ tgl($jendela[0]) }} dan {{ tgl($jendela[1]) }} (H-{{ config('ikes.pemesanan.h_min') }} sampai H-{{ config('ikes.pemesanan.h_maks') }}).</p>
            </div>
            <div>
                <label class="lbl" for="lokasi_acara">Lokasi Acara <span class="text-red-600">*</span></label>
                <input id="lokasi_acara" name="lokasi_acara" maxlength="255" value="{{ old('lokasi_acara') }}" class="inp {{ $field('lokasi_acara') }}" placeholder="Gedung / alamat acara">
                @error('lokasi_acara')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
            </div>
        </div>
        <div>
            <label class="lbl" for="lokasi_detail">Patokan / Detail Lokasi <span class="text-charcoal/40 font-normal">(opsional)</span></label>
            <input id="lokasi_detail" name="lokasi_detail" maxlength="255" value="{{ old('lokasi_detail') }}" class="inp {{ $field('lokasi_detail') }}" placeholder="Contoh: dekat alun-alun, gerbang samping">
            @error('lokasi_detail')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
        </div>
        @include('client._peta-picker', [
            'prefix' => 'lokasi', 'mode' => 'lokasi', 'utama' => '#lokasi_acara', 'detail' => '#lokasi_detail', 'salinDari' => 'alamat',
            'judul' => 'Titik lokasi acara (opsional)',
            'petunjuk' => 'Cari tempat acara atau klik peta untuk menandai titiknya. Lokasi dan patokan di atas terisi otomatis dan tetap bisa Anda ubah.',
        ])

        <button class="btn btn-p w-full py-4 tracking-wider border border-gold/40 shadow-lg shadow-burgundy/30">SIMPAN PEMESANAN</button>
    </form>

    <aside class="space-y-6 lg:sticky lg:top-28">
        <div class="card p-6"><p class="text-gold-dark tracking-[0.3em] text-xs uppercase mb-4">Layanan Dipilih</p><div id="panel"></div></div>

    </aside>
</section>
@include('client._katalog-layanan', ['layanan' => $layanan])
@endsection
@push('scripts')
<script>
// Konfigurasi peta; URL relatif agar tetap sama-origin walau APP_URL berbeda dari alamat yang dibuka di browser.
window.IKES_PETA = @json($petaCfg);
window.IKES_PEMESANAN = @json($pemesananCfg);
</script>
<script src="{{ asset('js/pemesanan-layanan.js') }}?v={{ filemtime(public_path('js/pemesanan-layanan.js')) }}"></script>
<script src="{{ asset('js/peta-picker.js') }}?v={{ filemtime(public_path('js/peta-picker.js')) }}" defer></script>
<script>
(() => {
    const PENUH = @json($tanggalPenuh), MAKS_TGL = {{ $maksPerTanggal }};
    const KHUSUS = @json($kapasitasKhusus);   // kapasitas khusus per tanggal dari admin (menggantikan MAKS_TGL pada tanggal itu)
    const TERPAKAI = @json($kuotaTerpakai);

    // Tanggal yang kuotanya penuh: tampilkan peringatan dan cegah kirim (server tetap memeriksa).
    const tgl = document.getElementById('tanggal_acara'), info = document.getElementById('tglPenuh');
    function cekTanggal() {
        const penuh = PENUH.includes(tgl.value);
        tgl.setCustomValidity(penuh ? 'Tanggal ini sudah penuh.' : '');
        const mk = KHUSUS[tgl.value] !== undefined ? KHUSUS[tgl.value] : MAKS_TGL;
        info.textContent = penuh ? (mk === 0 ? 'Tanggal ini ditutup untuk pemesanan baru. Pilih tanggal lain.' : 'Tanggal ini sudah penuh (maksimal ' + mk + ' pemesanan per tanggal). Pilih tanggal lain.') : '';
        info.classList.toggle('hidden', !penuh);
        // Sisa slot untuk tanggal terpilih (tanggal penuh sudah dijelaskan oleh pesan merah di atas).
        const sisaEl = document.getElementById('tglSisa');
        if (!tgl.value || penuh) { sisaEl.classList.add('hidden'); return; }
        const terpakai = parseInt(TERPAKAI[tgl.value], 10) || 0;
        sisaEl.textContent = terpakai > 0
            ? 'Tersisa ' + Math.max(0, mk - terpakai) + ' dari ' + mk + ' slot pada tanggal ini.'
            : 'Tanggal ini masih kosong (' + mk + ' slot tersedia).';
        sisaEl.classList.remove('hidden');
    }
    tgl.addEventListener('change', cekTanggal);

    cekTanggal();
})();
</script>
@endpush
