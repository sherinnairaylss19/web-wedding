@props(['p', 'vaAktif' => null, 'kurangDp' => 0, 'nominalDp' => 0, 'sisa' => 0])
{{-- Virtual Account OTOMATIS (gateway): tombol penerbitan, serta nomor dan tenggat VA yang sedang aktif. Hanya dirender di dalam $bisaKirim
     (status.blade.php), dan hanya bila gateway aktif. Nominal tidak dikirim dari browser: server menghitungnya dari kondisi pesanan.
     Semua nilai ter-escape; nomor untuk disalin hanya berisi digit. Atribut salin memakai data-salin-dinamis agar tidak bentrok
     dengan tombol salin VA statis (data-salin). --}}
@php
    $jenisPilihan = old('jenis_va', $kurangDp > 0 ? 'DP' : 'Pelunasan');
    $bankPilihan = old('bank_va', $vaAktif?->bank ?? 'BCA');
    $adaGalat = $errors->hasAny(['va', 'jenis_va', 'bank_va']);
    $nomorTampil = $vaAktif?->nomor_va ? trim(chunk_split($vaAktif->nomor_va, 4, ' ')) : null;
@endphp
<div id="va-dinamis" class="mx-6 mt-6 rounded-xl border border-gold/40 bg-ivory p-4 sm:p-5 scroll-mt-28">
    <h3 class="font-serif text-base text-burgundy">Virtual Account otomatis</h3>
    <p class="mt-1 text-xs leading-relaxed text-charcoal/70">Nomor khusus untuk pesanan ini dengan nominal sudah terisi. Pembayaran terdeteksi otomatis, jadi tidak perlu mengirim bukti transfer.</p>

    @if ($adaGalat)
        <div role="alert" class="mt-3 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            <p class="font-semibold">Virtual Account belum dapat dibuat</p>
            <p class="mt-0.5">{{ $errors->first('va') ?: ($errors->first('jenis_va') ?: $errors->first('bank_va')) }}</p>
        </div>
    @endif

    @if ($vaAktif)
        <div class="mt-3 rounded-xl border border-gold/30 bg-white p-3.5">
            <p class="text-[11px] font-semibold uppercase tracking-wider text-gold-dark">{{ $vaAktif->bank }} · {{ $vaAktif->jenis }}</p>
            <p class="mt-1 break-all font-mono text-lg font-semibold text-burgundy">{{ $nomorTampil }}</p>
            <dl class="mt-2 space-y-1 text-xs">
                <div class="flex justify-between gap-4"><dt class="text-charcoal/60">Nominal yang harus dibayar</dt><dd class="font-semibold text-burgundy">{{ rupiah($vaAktif->nominal) }}</dd></div>
                <div class="flex justify-between gap-4"><dt class="text-charcoal/60">Bayar sebelum</dt><dd class="font-semibold">{{ $vaAktif->kedaluwarsa_pada->copy()->timezone('Asia/Jakarta')->translatedFormat('l, j F Y, H:i') }} WIB</dd></div>
            </dl>
            <button type="button" data-salin-dinamis="{{ $vaAktif->nomor_va }}" aria-label="Salin nomor Virtual Account otomatis {{ $vaAktif->bank }}" class="btn btn-o mt-3 px-3 py-1.5 text-xs">
                <span data-salin-label aria-live="polite">Salin nomor</span>
            </button>
        </div>
        <p class="mt-2 text-[11px] leading-relaxed text-charcoal/60">Bayar tepat sebesar nominal di atas. Setelah batas waktu lewat, nomor ini tidak berlaku dan Anda dapat membuat yang baru.</p>
    @endif

    @if ($vaAktif)
        <details class="mt-3 text-xs" @if ($adaGalat) open @endif>
            <summary class="cursor-pointer font-medium text-burgundy underline underline-offset-4">Ganti jenis tagihan atau bank</summary>
    @endif
    <form method="POST" action="{{ route('pemesanan.va.store', $p) }}" class="mt-3 space-y-3" novalidate>
        @csrf
        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <label for="va_jenis" class="lbl">Jenis tagihan</label>
                <select id="va_jenis" name="jenis_va" class="inp @error('jenis_va') !border-red-400 @enderror" required>
                    @if ($kurangDp > 0)<option value="DP" @selected($jenisPilihan === 'DP')>DP · {{ rupiah($nominalDp) }}</option>@endif
                    <option value="Pelunasan" @selected($jenisPilihan === 'Pelunasan' || $kurangDp <= 0)>Pelunasan · {{ rupiah($sisa) }}</option>
                </select>
                @error('jenis_va')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="va_bank" class="lbl">Bank</label>
                <select id="va_bank" name="bank_va" class="inp @error('bank_va') !border-red-400 @enderror" required>
                    @foreach (\App\Models\TransaksiPembayaran::BANK as $bank)<option value="{{ $bank }}" @selected($bankPilihan === $bank)>{{ $bank }}</option>@endforeach
                </select>
                @error('bank_va')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
        </div>
        <button type="submit" class="btn btn-p w-full py-2.5 border border-gold/40 text-sm">{{ $vaAktif ? 'Buat VA baru' : 'Buat VA otomatis' }}</button>
    </form>
    @if ($vaAktif)
        </details>
    @endif

    @once
        @push('scripts')
        <script>
        (() => {
            const salin = async (teks) => {
                try {
                    if (navigator.clipboard && window.isSecureContext) { await navigator.clipboard.writeText(teks); return true; }
                } catch (e) {}
                try {
                    const t = document.createElement('textarea');
                    t.value = teks; t.setAttribute('readonly', ''); t.style.position = 'fixed'; t.style.opacity = '0';
                    document.body.appendChild(t); t.select();
                    const ok = document.execCommand('copy');
                    document.body.removeChild(t);
                    return ok;
                } catch (e) { return false; }
            };
            document.querySelectorAll('[data-salin-dinamis]').forEach((btn) => {
                const label = btn.querySelector('[data-salin-label]');
                const awal = label.textContent;
                let timer;
                btn.addEventListener('click', async () => {
                    label.textContent = (await salin(btn.dataset.salinDinamis)) ? 'Tersalin ✓' : 'Salin manual';
                    clearTimeout(timer);
                    timer = setTimeout(() => { label.textContent = awal; }, 2000);
                });
            });
        })();
        </script>
        @endpush
    @endonce
</div>
