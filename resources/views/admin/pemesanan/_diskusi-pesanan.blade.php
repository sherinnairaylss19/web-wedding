{{-- Kotak diskusi pesanan (tahap 5D), sisi admin: riwayat pesan dengan pelanggan dan form balasan / catatan.
     Dipakai oleh admin/pemesanan/show.blade.php; membutuhkan $p (relasi diskusi.admin dan klien dimuat). Balasan diproses
     Admin\DiskusiPesananController dan kembali ke #diskusi-pesanan. Semua teks dicetak dengan {{ }} (ter-escape penuh);
     isian lama dipertahankan lewat old() dan galat validasi tampil di bawah kolom. --}}
<div id="diskusi-pesanan" class="card overflow-hidden scroll-mt-28">
    <div class="px-6 py-4 border-b border-gold/20">
        <h2 class="font-serif text-lg text-burgundy">Diskusi Pesanan</h2>
        <p class="text-xs text-charcoal/60 mt-1">Percakapan dengan pelanggan pemilik pesanan ini. Setiap balasan dari sini <strong>dapat dilihat pelanggan</strong> di halaman status pesanannya.</p>
    </div>

    @include('diskusi._daftar', ['p' => $p, 'sebagai' => 'admin'])

    <form method="POST" action="{{ route('admin.pemesanan.diskusi.store', $p) }}" class="p-6 border-t border-gold/20 space-y-3" novalidate>
        @csrf
        <div>
            <label for="isi_diskusi" class="lbl">Balasan / catatan untuk pelanggan <span class="text-red-600">*</span></label>
            <textarea id="isi_diskusi" name="isi_diskusi" rows="3" minlength="{{ \App\Services\DiskusiPesananService::ISI_MIN }}" maxlength="{{ \App\Services\DiskusiPesananService::ISI_MAKS }}" placeholder="Contoh: Dekorasi akan dipasang H-1 pukul 14.00, mohon pastikan akses gedung terbuka." class="inp resize-none @error('isi_diskusi') !border-red-400 @enderror" required>{{ old('isi_diskusi') }}</textarea>
            <p class="mt-1 text-[11px] text-charcoal/50">Minimal {{ \App\Services\DiskusiPesananService::ISI_MIN }} dan maksimal {{ \App\Services\DiskusiPesananService::ISI_MAKS }} karakter.</p>
            @error('isi_diskusi')<p role="alert" class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
        </div>
        <button type="submit" class="btn btn-p btn-sm">Kirim Balasan</button>
    </form>
</div>
