{{-- Daftar notifikasi (tahap 5E), dipakai di sisi pelanggan dan admin.
     Membutuhkan: $daftar (paginator NotifikasiPesanan, relasi pemesanan dimuat), $ruteBuka dan $ruteBaca (nama rute), $kosong (teks bila kosong).
     Semua teks dicetak dengan {{ }} (ter-escape penuh). Tautan "Buka" melewati rute buka yang menandai dibaca lalu mengalihkan ke URL
     internal; tombol "Tandai dibaca" hanya muncul untuk yang belum dibaca. --}}
@if ($daftar->isEmpty())
    <div class="card p-10 text-center text-sm text-charcoal/60">{{ $kosong }}</div>
@else
    <ul class="grid gap-3">
        @foreach ($daftar as $n)
            <li id="notifikasi-{{ $n->id }}" class="card p-4 sm:p-5 flex flex-col sm:flex-row gap-3 sm:items-center {{ $n->sudahDibaca() ? '' : 'bg-ivory' }}" @unless ($n->sudahDibaca()) style="border-left: 4px solid #D4AF37" @endunless>
                <span class="w-11 h-11 rounded-full bg-burgundy text-gold border-2 border-gold flex items-center justify-center text-lg shrink-0" aria-hidden="true">{{ $n->ikon() }}</span>
                <div class="flex-1 min-w-0">
                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <p class="font-medium text-burgundy break-words {{ $n->sudahDibaca() ? '' : 'font-semibold' }}">{{ $n->judul }}</p>
                        @unless ($n->sudahDibaca())<span class="text-[10px] font-semibold uppercase tracking-wider rounded-full px-2 py-0.5 bg-burgundy text-gold">Baru</span>@endunless
                    </div>
                    <p class="text-sm text-charcoal/75 mt-1 leading-relaxed whitespace-pre-line break-words">{{ $n->pesan }}</p>
                    <p class="mt-1.5 flex flex-wrap gap-x-3 gap-y-0.5 text-[11px] text-charcoal/50">
                        <span>{{ $n->labelJenis() }}</span>
                        @if ($n->pemesanan)<span class="font-mono">{{ $n->pemesanan->kode }}</span>@endif
                        <span>{{ $n->created_at->copy()->timezone('Asia/Jakarta')->translatedFormat('j M Y, H:i') }} WIB</span>
                    </p>
                </div>
                <div class="flex flex-wrap gap-2 shrink-0">
                    @if ($n->urlAman())<a href="{{ route($ruteBuka, $n->id) }}" class="btn btn-p btn-sm">Buka</a>@endif
                    @unless ($n->sudahDibaca())
                        <form method="POST" action="{{ route($ruteBaca, $n->id) }}">@csrf<button class="btn btn-o btn-sm">Tandai dibaca</button></form>
                    @endunless
                </div>
            </li>
        @endforeach
    </ul>
    <div class="mt-4">{{ $daftar->links() }}</div>
@endif
