{{-- Pemilih titik lokasi (Leaflet + OpenStreetMap) untuk Alamat Client atau Lokasi Acara. Skrip: public/js/peta-picker.js.
     Variabel: $prefix ('alamat' | 'lokasi', nama field menjadi {prefix}_lat dan {prefix}_lng), $mode (sama dengan $prefix),
     $judul, $petunjuk, $utama (selector kolom alamat yang diisi otomatis), $detail (selector kolom detail, atau null),
     $salinDari (opsional: mode peta sumber, mis. 'alamat'; bila diisi muncul tombol untuk menyalin titiknya ke peta ini).

     Kolom latitude/longitude di bawah adalah input biasa dan sumber data yang dikirim ke server. Tanpa JavaScript, atau
     bila peta/pencarian gagal dimuat, pengguna tetap bisa mengisinya manual. --}}
@php
    $namaLat = "{$prefix}_lat";
    $namaLng = "{$prefix}_lng";
    $galat = $errors->first($namaLat) ?: $errors->first($namaLng);
    $salinDari = $salinDari ?? null;
@endphp
<div class="rounded-xl border border-gold/30 bg-ivory/60 p-4 space-y-3" data-peta data-mode="{{ $mode }}" data-utama="{{ $utama }}" @if ($detail) data-detail="{{ $detail }}" @endif @if ($salinDari) data-salin-dari="{{ $salinDari }}" @endif>
    <div>
        <p class="text-sm font-medium text-burgundy">{{ $judul }}</p>
        <p class="text-[11px] text-charcoal/60 mt-0.5">{{ $petunjuk }}</p>
    </div>

    {{-- Tersembunyi sampai skrip siap: tanpa JavaScript, kolom pencarian tidak berguna. --}}
    <div class="hidden" data-cari-wrap>
        <label class="sr-only" for="cari-{{ $prefix }}">Cari lokasi</label>
        <div class="flex gap-2">
            <input id="cari-{{ $prefix }}" type="search" maxlength="150" autocomplete="off" class="inp flex-1 min-w-0" placeholder="Nama tempat, alamat, atau tempel link/koordinat Google Maps" data-cari>
            <button type="button" class="btn btn-o btn-sm shrink-0" data-cari-btn>Cari Lokasi</button>
        </div>
        <ul class="hidden mt-2 max-h-52 overflow-auto rounded-xl border border-gold/30 bg-white divide-y divide-gray-100" data-hasil></ul>
    </div>

    {{-- Tombol lokasi GPS: tersembunyi sampai skrip memastikan browser mendukung geolokasi. --}}
    <button type="button" class="hidden btn btn-o btn-sm" data-lokasi-saya>Gunakan lokasi saya</button>

    {{-- Tombol salin: tersembunyi sampai skrip siap (tanpa JavaScript, pengguna cukup mengisi koordinat manual). --}}
    @if ($salinDari)
        <div class="hidden" data-salin-wrap>
            <button type="button" class="btn btn-o btn-sm" data-salin>Salin titik dari Alamat Client</button>
        </div>
    @endif

    <p class="text-xs text-charcoal/60" role="status" aria-live="polite" data-status></p>
    <button type="button" class="hidden btn btn-o btn-sm max-w-full text-left" data-ganti></button>
    <div class="peta-kanvas hidden h-64 rounded-xl border border-gold/30 overflow-hidden" data-kanvas></div>

    {{-- Panel alamat lengkap titik terpilih (diisi skrip setelah titik dipilih atau digeser). --}}
    <div class="hidden rounded-xl border border-gold/40 bg-white p-3 text-xs space-y-1" data-panel>
        <p class="text-[10px] uppercase tracking-wider text-gold-dark">Alamat titik terpilih</p>
        <p class="font-medium text-burgundy" data-panel-nama></p>
        <p class="text-charcoal/70 leading-snug" data-panel-alamat></p>
        <p class="font-mono text-[11px] text-charcoal/50" data-panel-koordinat></p>
        <button type="button" class="btn btn-o btn-sm mt-1" data-panel-salin>Salin alamat</button>
    </div>

    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
        <a href="#" target="_blank" rel="noopener" class="hidden text-burgundy underline" data-lihat>Lihat di Google Maps</a>
        <button type="button" class="hidden text-red-700 underline" data-hapus>Hapus titik</button>
    </div>

    <details class="text-xs" @if ($galat) open @endif>
        <summary class="cursor-pointer text-burgundy font-medium">Isi koordinat secara manual</summary>
        <div class="grid grid-cols-2 gap-3 mt-3">
            <div>
                <label class="lbl" for="{{ $namaLat }}">Latitude</label>
                <input id="{{ $namaLat }}" name="{{ $namaLat }}" type="number" step="any" min="-90" max="90" value="{{ old($namaLat) }}" class="inp {{ $errors->has($namaLat) ? 'border-red-500' : '' }}" placeholder="-6.3270000" data-lat>
            </div>
            <div>
                <label class="lbl" for="{{ $namaLng }}">Longitude</label>
                <input id="{{ $namaLng }}" name="{{ $namaLng }}" type="number" step="any" min="-180" max="180" value="{{ old($namaLng) }}" class="inp {{ $errors->has($namaLng) ? 'border-red-500' : '' }}" placeholder="108.3200000" data-lng>
            </div>
        </div>
        <p class="text-[11px] text-charcoal/50 mt-2">Isi latitude dan longitude berpasangan, atau kosongkan keduanya. Titik peta bersifat opsional.</p>
    </details>
    @if ($galat)<p class="text-xs text-red-600" role="alert">{{ $galat }}</p>@endif

    <noscript><p class="text-[11px] text-charcoal/60">JavaScript nonaktif, jadi peta tidak tersedia. Isi alamat dan koordinat secara manual.</p></noscript>
</div>