@props(['p'])
{{-- Instruksi Virtual Account STATIS (config/pembayaran.php). Hanya informasi: tidak mengubah form/konfirmasi pembayaran.
     Semua nilai ter-escape; nomor untuk disalin hanya berisi digit (lihat VirtualAccountStatisService). --}}
@php($vaDaftar = app(\App\Services\VirtualAccountStatisService::class)->daftar())
<div id="va-statis" class="mx-6 mt-6 rounded-xl border border-gold/40 bg-ivory p-4 sm:p-5">
    <h3 class="font-serif text-base text-burgundy">Bayar lewat Virtual Account</h3>

    @if ($vaDaftar === [])
        <p class="mt-1.5 text-xs leading-relaxed text-charcoal/70">Nomor Virtual Account belum tersedia saat ini. Silakan gunakan transfer manual, atau <a href="{{ $p->waTanyaUrl() }}" target="_blank" rel="noopener" class="text-burgundy underline">tanyakan lewat WhatsApp</a>.</p>
    @else
        <p class="mt-1 text-xs leading-relaxed text-charcoal/70">Pilih salah satu bank di bawah. Nomor ini tetap (statis) dan sama untuk semua pelanggan, jadi isi nominal sesuai tagihan Anda.</p>

        <ul class="mt-3 grid gap-3 sm:grid-cols-2">
            @foreach ($vaDaftar as $va)
                <li class="rounded-xl border border-gold/30 bg-white p-3.5">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-gold-dark">{{ $va['bank'] }}</p>
                    <p class="mt-1 break-all font-mono text-lg font-semibold text-burgundy">{{ $va['nomor_tampil'] }}</p>
                    @if ($va['atas_nama'])<p class="mt-0.5 text-xs text-charcoal/70">a.n. {{ $va['atas_nama'] }}</p>@endif
                    @if ($va['catatan'])<p class="mt-1 text-[11px] leading-relaxed text-charcoal/60">{{ $va['catatan'] }}</p>@endif
                    <button type="button" data-salin="{{ $va['nomor'] }}" aria-label="Salin nomor Virtual Account {{ $va['bank'] }}" class="btn btn-o mt-3 px-3 py-1.5 text-xs">
                        <span data-salin-label aria-live="polite">Salin nomor</span>
                    </button>
                </li>
            @endforeach
        </ul>

        <ol class="mt-4 list-decimal space-y-1 pl-5 text-xs leading-relaxed text-charcoal/70">
            <li>Buka m-banking atau ATM, pilih menu transfer ke Virtual Account.</li>
            <li>Masukkan nomor Virtual Account di atas, lalu isi nominal DP atau sisa tagihan sesuai pesanan {{ $p->kode }}.</li>
            <li>Simpan bukti transaksi, lalu isi formulir konfirmasi di bawah (cukup nomor referensi, bukti bersifat opsional).</li>
        </ol>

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
                document.querySelectorAll('[data-salin]').forEach((btn) => {
                    const label = btn.querySelector('[data-salin-label]');
                    const awal = label.textContent;
                    let timer;
                    btn.addEventListener('click', async () => {
                        label.textContent = (await salin(btn.dataset.salin)) ? 'Tersalin ✓' : 'Salin manual';
                        clearTimeout(timer);
                        timer = setTimeout(() => { label.textContent = awal; }, 2000);
                    });
                });
            })();
            </script>
            @endpush
        @endonce
    @endif
</div>
