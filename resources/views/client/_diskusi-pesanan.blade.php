{{-- Kotak diskusi pesanan (tahap 5D), sisi pelanggan: riwayat pesan dengan tim Ike's Gallery dan form pesan baru.
     Dipakai oleh client/status.blade.php; membutuhkan $p (relasi diskusi dimuat). Pesan diproses DiskusiPesananController
     (rute pemesanan.diskusi.store) dan kembali ke #diskusi-pesanan. Semua teks dicetak dengan {{ }} (ter-escape penuh);
     isian lama dipertahankan lewat old() dan galat validasi tampil di bawah kolom. --}}
@php $galatDiskusi = $errors->has('isi_diskusi'); @endphp
<div id="diskusi-pesanan" class="card overflow-hidden scroll-mt-28">
    <div class="px-6 py-4 border-b border-gold/20">
        <h2 class="font-serif text-lg text-burgundy">Diskusi Pesanan</h2>
        <p class="text-xs text-charcoal/60 mt-1">Punya pertanyaan atau catatan tambahan untuk pesanan {{ $p->kode }}? Tulis di sini; tim kami akan membalas di kotak ini. Hanya Anda dan tim Ike's Gallery yang dapat melihatnya.</p>
    </div>

    @include('diskusi._daftar', ['p' => $p, 'sebagai' => 'pelanggan'])

    <form method="POST" action="{{ route('pemesanan.diskusi.store', $p) }}" class="p-6 border-t border-gold/20 space-y-3" novalidate>
        @csrf
        <div>
            <label for="isi_diskusi" class="lbl">Pesan Anda <span class="text-red-600">*</span></label>
            <textarea id="isi_diskusi" name="isi_diskusi" rows="3" minlength="{{ \App\Services\DiskusiPesananService::ISI_MIN }}" maxlength="{{ \App\Services\DiskusiPesananService::ISI_MAKS }}" placeholder="Tulis pertanyaan atau catatan Anda untuk tim kami" class="inp resize-none @error('isi_diskusi') !border-red-400 @enderror" required>{{ old('isi_diskusi') }}</textarea>
            <p class="mt-1 text-[11px] text-charcoal/50">Minimal {{ \App\Services\DiskusiPesananService::ISI_MIN }} dan maksimal {{ \App\Services\DiskusiPesananService::ISI_MAKS }} karakter.</p>
            @error('isi_diskusi')<p role="alert" class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
        </div>
        <button type="submit" class="btn btn-p w-full py-3 border border-gold/40">Kirim Pesan</button>
    </form>
</div>
