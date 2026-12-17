{{-- Satu baris layanan di form pemesanan: pilihan layanan, jumlah, benefit, custom request, dan rincian harga layanan ini.
     Isi benefit dan rincian harga diisi oleh public/js/pemesanan-layanan.js.
     Variabel: $i (indeks pada nama field; '__I__' untuk <template> yang diisi JS), $it (nilai lama / awal),
     $layanan (koleksi Layanan aktif). Dirender di server agar old() dan pesan error per baris tetap terjaga. --}}
@php
    $idPilih = $it['layanan_id'] ?? null;
    $err = fn (string $f) => $errors->first("items.{$i}.{$f}");
    // Benefit isian lama setelah validasi gagal ([] = semua poin dihapus); null = pakai benefit katalog.
    $benefitLama = is_array($it['custom_benefits'] ?? null) ? array_values(array_filter($it['custom_benefits'], 'is_string')) : null;
@endphp
<div class="rounded-xl border border-gold/30 bg-ivory/60 p-4 space-y-3" data-row data-index="{{ $i }}" @if ($benefitLama !== null) data-lama="{{ json_encode($benefitLama) }}" @endif>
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
    <p class="text-[11px] text-charcoal/50" data-info-wedding hidden>Paket Wedding sudah dipilih di baris lain. Baris ini hanya bisa diisi layanan Catering.</p>

    <div class="rounded-xl border border-gold/30 bg-white/80 p-3" data-benefit hidden>
        <div class="flex items-center justify-between gap-3 mb-2">
            <p class="text-[11px] tracking-[0.2em] uppercase font-semibold text-gold-dark">Benefit Layanan</p>
            <span class="text-[11px] text-charcoal/50" data-benefit-jumlah></span>
        </div>
        <input type="hidden" name="items[{{ $i }}][custom_benefits][]" value="" data-penanda disabled>
        <ul class="space-y-2" data-benefit-daftar></ul>
        <p class="text-xs text-charcoal/50" data-benefit-kosong hidden>Belum ada poin benefit.</p>
        <div class="mt-2 rounded-lg border border-dashed border-gold/40 px-3 py-2" data-dihapus hidden>
            <p class="text-[11px] text-charcoal/50 mb-1">Benefit bawaan yang dihapus</p>
            <ul class="space-y-1" data-dihapus-daftar></ul>
        </div>
        <button type="button" class="mt-2 text-xs font-medium text-burgundy hover:text-gold-dark transition disabled:opacity-40 disabled:cursor-not-allowed" aria-expanded="false" data-tambah-benefit>＋ Tambah Benefit</button>
        {{-- Pilihan item tambahan; daftarnya diisi JS dari IKES_PEMESANAN.addon sesuai kategori layanan. --}}
        <div class="mt-2 rounded-xl border border-gold/50 bg-ivory p-2" data-pilih-benefit hidden>
            <input type="search" class="inp w-full text-sm" placeholder="Cari item tambahan…" aria-label="Cari item tambahan" autocomplete="off" data-cari-item>
            <ul class="mt-2 max-h-56 overflow-y-auto" data-item-daftar></ul>
            <p class="text-xs text-charcoal/50 px-2 py-2" data-item-kosong hidden></p>
            <button type="button" class="w-full mt-1 border-t border-gold/30 px-2 pt-2 pb-1 text-left text-xs font-medium text-burgundy hover:text-gold-dark transition" data-item-manual>Lainnya (ketik manual)</button>
        </div>
        <p class="text-xs text-red-600 mt-1" role="alert" data-benefit-error>{{ $err('custom_benefits') }}</p>
    </div>

    <div>
        <label class="lbl" for="req-{{ $i }}">Custom request untuk layanan ini <span class="text-charcoal/40 font-normal">(opsional)</span></label>
        <textarea id="req-{{ $i }}" name="items[{{ $i }}][custom_request]" rows="2" maxlength="1000" class="inp resize-none {{ $err('custom_request') ? 'border-red-500' : '' }}" placeholder="Contoh: dekorasi dominan warna emas, atau tanpa pedas dan tanpa kacang" data-request>{{ $it['custom_request'] ?? '' }}</textarea>
        <p class="text-[11px] text-charcoal/50 mt-1"><span data-hitung>0</span>/1000 karakter</p>
    </div>

    <div class="border-t border-gold/30 pt-3" data-rincian aria-live="polite" hidden></div>

    @foreach (['layanan_id', 'jumlah', 'custom_request'] as $f)
        @if ($m = $err($f))<p class="text-xs text-red-600" role="alert">{{ $m }}</p>@endif
    @endforeach
</div>
