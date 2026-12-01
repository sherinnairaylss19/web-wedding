{{-- Daftar pesan kotak diskusi pesanan (tahap 5D), dipakai di sisi pelanggan dan admin.
     Membutuhkan: $p (pesanan, relasi diskusi dimuat; di sisi admin juga diskusi.admin dan klien) dan $sebagai ('pelanggan' | 'admin').
     Urutan kronologis (terlama di atas) berasal dari relasi Pemesanan::diskusi(). Seluruh isi pesan dicetak dengan {{ }} (ter-escape penuh);
     whitespace-pre-line menjaga baris baru tanpa pernah memakai HTML mentah. --}}
@if ($p->diskusi->isEmpty())
    <p class="px-6 py-8 text-sm text-center text-charcoal/50">Belum ada pesan. Tulis pesan pertama di bawah.</p>
@else
    <ol class="px-4 sm:px-6 py-5 space-y-4 max-h-[32rem] overflow-y-auto" aria-label="Riwayat diskusi pesanan {{ $p->kode }}">
        @foreach ($p->diskusi as $d)
            @php
                $milikSendiri = $d->pengirim_peran === $sebagai;
                $nama = match (true) {
                    $d->dariPelanggan() && $sebagai === 'pelanggan' => 'Anda',
                    $d->dariPelanggan() => $p->klien?->nama ?? 'Pelanggan',
                    $sebagai === 'admin' => $d->admin?->nama ?? 'Admin',
                    default => "Tim Ike's Gallery",
                };
            @endphp
            <li class="flex {{ $milikSendiri ? 'justify-end' : 'justify-start' }}">
                <div class="max-w-[85%] rounded-2xl px-4 py-3 text-sm shadow-sm {{ $milikSendiri ? 'bg-burgundy text-white rounded-br-sm' : 'bg-ivory border border-gold/40 text-charcoal rounded-bl-sm' }}">
                    <p class="text-[11px] font-semibold uppercase tracking-wider {{ $milikSendiri ? 'text-gold' : 'text-burgundy' }}">{{ $nama }}</p>
                    <p class="mt-1 whitespace-pre-line break-words leading-relaxed">{{ $d->isi }}</p>
                    <p class="mt-1.5 text-[10px] {{ $milikSendiri ? 'text-white/60' : 'text-charcoal/50' }}">{{ $d->created_at->copy()->timezone('Asia/Jakarta')->translatedFormat('j M Y, H:i') }} WIB</p>
                </div>
            </li>
        @endforeach
    </ol>
@endif
