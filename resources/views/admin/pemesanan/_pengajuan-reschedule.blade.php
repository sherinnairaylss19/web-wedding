{{-- Pengajuan reschedule dari pelanggan (5C-admin): antrean tinjauan di halaman detail pesanan. Dipasang oleh admin/pemesanan/show.blade.php.
     Setujui memindahkan tanggal acara; Tolak wajib beralasan (dilihat pelanggan). Logika dan penguncian: App\Services\PengajuanRescheduleService.
     Galat memakai kunci 'pengajuan', 'catatan_admin', dan 'alasan_penolakan' (bukan 'tanggal_baru'/'alasan_tolak', yang dipakai modal Ubah Tanggal
     dan kartu Konfirmasi Pembayaran di halaman yang sama). Semua isian pelanggan dan admin ditampilkan dengan {{ }} (ter-escape). --}}
@php
    $daftarR = $p->pengajuanReschedule->sortByDesc('id')->values();
    $rMenunggu = $daftarR->firstWhere('status', \App\Models\PengajuanReschedule::MENUNGGU);
    $jumlahR = $daftarR->where('status', \App\Models\PengajuanReschedule::MENUNGGU)->count();
    $galatR = $errors->first('pengajuan');
    $bisaSetuju = $p->masihBerjalan();
    // Kapasitas tanggal yang diminta: pengaturan khusus admin bila ada (dikirim controller), selain itu kapasitas bawaan.
    $maksKuota = (int) ($maksPengajuan ?? config('ikes.pemesanan.maks_per_tanggal'));
@endphp
@if ($daftarR->isNotEmpty() || $galatR)
<div id="pengajuan-reschedule" class="card overflow-hidden scroll-mt-28 {{ $jumlahR > 0 ? 'ring-1 ring-gold/60' : '' }}">
    <div class="px-6 py-4 border-b border-gold/20 flex flex-wrap items-center justify-between gap-2">
        <div>
            <h2 class="font-serif text-lg text-burgundy">Pengajuan Reschedule Pelanggan</h2>
            <p class="text-xs text-charcoal/60 mt-0.5">Pelanggan meminta pindah tanggal acara. Tanggal acara baru berubah setelah Anda menyetujui.</p>
        </div>
        @if ($jumlahR > 0)<span class="badge b-amber">{{ $jumlahR }} menunggu tanggapan</span>@endif
    </div>

    @if ($galatR)
        <div role="alert" class="mx-6 mt-6 rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3">
            <p class="font-semibold">Pengajuan tidak dapat diproses</p>
            <p class="mt-0.5">{{ $galatR }}</p>
        </div>
    @endif

    <ul class="divide-y divide-gray-100">
        @foreach ($daftarR as $x)
        @php
            $menunggu = $x->status === \App\Models\PengajuanReschedule::MENUNGGU;
            // Form yang barusan gagal divalidasi dibuka kembali dan isiannya dipertahankan; hanya untuk pengajuan yang bersangkutan.
            $iniGagal = (string) old('_pengajuan') === (string) $x->id;
            $tolakBuka = $iniGagal && $errors->has('alasan_penolakan');
        @endphp
        <li class="p-6 text-sm space-y-3">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="font-medium text-burgundy">{{ tgl_long($x->tanggal_lama) }} → {{ tgl_long($x->tanggal_baru) }}</p>
                    <p class="text-xs text-charcoal/60 mt-0.5">Diajukan {{ tgl($x->created_at) }}@if ($x->pelanggan) oleh {{ $x->pelanggan->nama }}@endif</p>
                </div>
                <x-badge :t="$x->status" />
            </div>

            <p class="text-xs text-charcoal/70 whitespace-pre-line"><span class="text-charcoal/50">Alasan pelanggan:</span> {{ $x->alasan }}</p>

            @if ($menunggu)
                <div class="rounded-xl bg-ivory border border-gold/30 p-4 text-xs space-y-1.5">
                    <div class="flex justify-between gap-4"><span class="text-charcoal/60">Tanggal acara saat ini</span><span class="font-medium">{{ tgl_long($p->tanggal_acara) }}</span></div>
                    <div class="flex justify-between gap-4"><span class="text-charcoal/60">Tanggal yang diminta</span><span class="font-medium text-burgundy">{{ tgl_long($x->tanggal_baru) }}</span></div>
                    @if ($rMenunggu && $rMenunggu->id === $x->id && $kuotaPengajuan !== null)
                        <div class="flex justify-between gap-4"><span class="text-charcoal/60">Kuota tanggal yang diminta</span>
                            <span class="{{ $kuotaPengajuan > 0 ? '' : 'text-red-700 font-semibold' }}">{{ $kuotaPengajuan > 0 ? $kuotaPengajuan . ' dari ' . $maksKuota . ' slot tersisa' : 'Penuh (' . $maksKuota . ' dari ' . $maksKuota . ' terpakai)' }}</span></div>
                    @endif
                </div>

                @if ($p->tanggal_acara->toDateString() !== $x->tanggal_lama->toDateString())
                    <p class="rounded-xl bg-amber-50 border border-amber-200 px-4 py-2.5 text-xs text-amber-900">Tanggal acara sudah berubah sejak pengajuan dibuat (semula {{ tgl_long($x->tanggal_lama) }}). Periksa Riwayat Perubahan Tanggal sebelum memutuskan.</p>
                @endif

                @unless ($bisaSetuju)
                    <p class="rounded-xl bg-red-50 border border-red-200 px-4 py-2.5 text-xs text-red-800">Pesanan ini berstatus {{ $p->status_pemesanan }}, sehingga pengajuan tidak dapat disetujui. Anda tetap dapat menolaknya dengan alasan.</p>
                @endunless

                <div class="space-y-3">
                    @if ($bisaSetuju)
                    <form method="POST" action="{{ route('admin.pemesanan.pengajuan-reschedule.setujui', [$p, $x]) }}" class="flex flex-wrap items-end gap-3"
                          data-konfirmasi="Setujui pengajuan dan pindahkan tanggal acara ke {{ tgl_long($x->tanggal_baru) }}?" onsubmit="return confirm(this.dataset.konfirmasi)">
                        @csrf
                        <input type="hidden" name="_pengajuan" value="{{ $x->id }}">
                        <div class="flex-1 min-w-[14rem]">
                            <label for="catatan_setuju_{{ $x->id }}" class="lbl">Catatan untuk pelanggan <span class="text-charcoal/40 font-normal">(opsional)</span></label>
                            <input id="catatan_setuju_{{ $x->id }}" name="catatan_admin" maxlength="255" value="{{ $iniGagal ? old('catatan_admin') : '' }}" placeholder="Contoh: Tanggal baru sudah kami amankan" class="inp {{ $iniGagal && $errors->has('catatan_admin') ? '!border-red-400' : '' }}">
                            @if ($iniGagal && $errors->has('catatan_admin'))<p class="mt-1 text-xs text-red-700">{{ $errors->first('catatan_admin') }}</p>@endif
                        </div>
                        <button type="submit" class="btn btn-p btn-sm border border-gold/40">✓ Setujui &amp; Pindahkan Tanggal</button>
                    </form>
                    @endif

                    <details @if ($tolakBuka) open @endif>
                        <summary class="btn btn-r btn-sm list-none cursor-pointer inline-flex">✕ Tolak</summary>
                        <form method="POST" action="{{ route('admin.pemesanan.pengajuan-reschedule.tolak', [$p, $x]) }}" class="mt-3 space-y-2 max-w-xl">
                            @csrf
                            <input type="hidden" name="_pengajuan" value="{{ $x->id }}">
                            <label for="alasan_penolakan_{{ $x->id }}" class="lbl">Alasan penolakan <span class="text-red-600">*</span> <span class="text-charcoal/40 font-normal">(dilihat pelanggan)</span></label>
                            <textarea id="alasan_penolakan_{{ $x->id }}" name="alasan_penolakan" rows="2" minlength="5" maxlength="255" required placeholder="Contoh: Tanggal tersebut sudah penuh, silakan ajukan tanggal lain"
                                      class="inp resize-none {{ $tolakBuka ? '!border-red-400' : '' }}">{{ $tolakBuka ? old('alasan_penolakan') : '' }}</textarea>
                            @if ($tolakBuka)<p class="text-xs text-red-700">{{ $errors->first('alasan_penolakan') }}</p>@endif
                            <button type="submit" class="btn btn-p btn-sm !bg-red-700">Tolak Pengajuan</button>
                        </form>
                    </details>
                </div>
            @elseif ($x->status === \App\Models\PengajuanReschedule::DITOLAK)
                <div class="rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-xs text-red-800">
                    <p class="font-semibold">Ditolak{{ $x->pemroses ? ' oleh ' . $x->pemroses->nama : '' }}{{ $x->diproses_pada ? ' · ' . tgl($x->diproses_pada) : '' }}</p>
                    <p class="mt-0.5 whitespace-pre-line">Alasan: {{ $x->catatan_admin ?: '-' }}</p>
                </div>
            @else
                <div class="rounded-xl bg-green-50 border border-green-200 px-4 py-2.5 text-xs text-green-800">
                    <p>Disetujui{{ $x->pemroses ? ' oleh ' . $x->pemroses->nama : '' }}{{ $x->diproses_pada ? ' · ' . tgl($x->diproses_pada) : '' }} · tanggal acara dipindahkan ke {{ tgl_long($x->tanggal_baru) }}.</p>
                    @if ($x->catatan_admin)<p class="mt-0.5 whitespace-pre-line">Catatan: {{ $x->catatan_admin }}</p>@endif
                </div>
            @endif
        </li>
        @endforeach
    </ul>
</div>
@endif
