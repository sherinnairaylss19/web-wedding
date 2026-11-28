{{-- Satu baris layanan di form pemesanan: pilihan layanan, jumlah, dan custom request khusus layanan ini.
     Variabel: $i (indeks pada nama field; '__I__' untuk <template> yang diisi JS), $it (nilai lama / awal),
     $layanan (koleksi Layanan aktif). Dirender di server agar old() dan pesan error per baris tetap terjaga. --}}
@php
    $idPilih = $it['layanan_id'] ?? null;
    $err = fn (string $f) => $errors->first("items.{$i}.{$f}");
@endphp
<div class="rounded-xl border border-gold/30 bg-ivory/60 p-4 space-y-3" data-row>
    <div class="flex flex-col sm:flex-row gap-3 sm:items-center">
        <select name="items[{{ $i }}][layanan_id]" class="inp flex-1 min-w-0 {{ $err('layanan_id') ? 'border-red-500' : '' }}" aria-label="Layanan" data-layanan>
            <option value="">— Pilih layanan —</option>
            @foreach ($layanan->groupBy('kategori') as $kategori => $daftar)
                <optgroup label="{{ $kategori }}">
                    @foreach ($daftar as $l)
                        <option value="{{ $l->id }}" data-nama="{{ $l->nama }}" data-kategori="{{ $l->kategori }}" data-harga="{{ (int) $l->harga }}" data-satuan="{{ $l->satuan }}" @selected((string) $idPilih === (string) $l->id)>{{ $l->nama }} ({{ rupiah($l->harga) }}{{ $l->satuan ? ' ' . $l->satuan : '' }})</option>
                    @endforeach
                </optgroup>
            @endforeach
        </select>
        <input type="number" min="1" max="100000" name="items[{{ $i }}][jumlah]" value="{{ $it['jumlah'] ?? 1 }}" aria-label="Jumlah" class="inp sm:w-28 {{ $err('jumlah') ? 'border-red-500' : '' }}" data-jumlah>
        <button type="button" class="text-charcoal/40 hover:text-red-600 text-2xl leading-none px-2 self-end sm:self-auto" aria-label="Hapus baris layanan" data-hapus-baris>×</button>
    </div>

    <div>
        <label class="lbl" for="req-{{ $i }}">Custom request untuk layanan ini <span class="text-charcoal/40 font-normal">(opsional)</span></label>
        <textarea id="req-{{ $i }}" name="items[{{ $i }}][custom_request]" rows="2" maxlength="1000" class="inp resize-none {{ $err('custom_request') ? 'border-red-500' : '' }}" placeholder="Contoh: dekorasi dominan warna emas, atau tanpa pedas dan tanpa kacang" data-request>{{ $it['custom_request'] ?? '' }}</textarea>
        <p class="text-[11px] text-charcoal/50 mt-1"><span data-hitung>0</span>/1000 karakter</p>
    </div>

    @foreach (['layanan_id', 'jumlah', 'custom_request'] as $f)
        @if ($m = $err($f))<p class="text-xs text-red-600" role="alert">{{ $m }}</p>@endif
    @endforeach
</div>
