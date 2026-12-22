@extends('layouts.public')
@section('title', "Status Pesanan {$p->kode} – Ike's Gallery")
@section('eyebrow', 'Status Pesanan')
@section('judul', 'Perkembangan Pesanan Anda')
@section('sub', 'Rincian dan status pesanan Anda. Perubahan pesanan dibicarakan lewat konsultasi WhatsApp bersama tim kami.')
@section('content')
@php
    $bayar = (int) $p->pembayaran->sum('nominal');
    $sisa = max(0, $p->total_biaya - $bayar);
    $kembali = (int) $p->pengembalian->sum('nominal');
    $baris = 'flex justify-between gap-6 py-2.5 border-b border-gray-100 text-sm';

    // Konfirmasi pembayaran (bukti transfer yang menunggu verifikasi admin). Diurutkan per id agar urutannya pasti.
    $riwayatK = $p->konfirmasiPembayaran->sortByDesc('id')->values();
    $menunggu = $riwayatK->firstWhere('status', \App\Models\KonfirmasiPembayaran::MENUNGGU);
    $kTerakhir = $riwayatK->first();
    // Form hanya dibuka bila pesanan masih bisa menerima pembayaran dan tidak ada konfirmasi yang sedang menunggu (aturan yang sama dengan service).
    $menungguHarga = $p->menungguHarga();
    $bisaKirim = $p->status_pemesanan !== 'Dibatalkan' && $sisa > 0 && ! $menunggu && ! $menungguHarga;
    $kurangDp = max(0, $p->dpTarget() - $bayar);
    $nominalDp = $kurangDp > 0 ? min($kurangDp, $sisa) : $sisa;
    $jenisAwal = old('jenis_pembayaran', $kurangDp > 0 ? 'DP' : 'Pelunasan');
    $tglMin = $p->created_at->copy()->timezone('Asia/Jakarta')->toDateString();
    $tglMaks = now('Asia/Jakarta')->toDateString();
    // Galat khusus kartu konfirmasi pembayaran (bukan semua galat halaman, agar galat form reschedule tidak ikut tampil di sini).
    $adaGalat = $errors->hasAny(['konfirmasi', 'jenis_pembayaran', 'kanal', 'nominal', 'tanggal_bayar', 'bukti_transfer', 'referensi', 'catatan']);
    // Galat tombol "Buat VA otomatis" (kunci terpisah dari form konfirmasi manual). Dicetak di kartu VA; bila kartu tidak tampil
    // (gateway nonaktif atau pesanan tidak lagi bisa dibayar), dicetak sebagai peringatan tersendiri agar tidak hilang diam-diam.
    $adaGalatVa = $errors->hasAny(['va', 'jenis_va', 'bank_va']);

    // Pengajuan reschedule mandiri. $alasanTidakBisaReschedule (dari controller): null = layak, teks = penjelasan belum/tidak bisa.
    $riwayatR = $p->pengajuanReschedule;
    $rMenunggu = $riwayatR->firstWhere('status', \App\Models\PengajuanReschedule::MENUNGGU);
    $bisaReschedule = $alasanTidakBisaReschedule === null;
    $galatReschedule = $errors->hasAny(['reschedule', 'tanggal_baru', 'alasan']);

    // Pembatalan mandiri. $alasanTidakBisaBatal (dari controller): null = layak (form tampil), teks = penjelasan belum/tidak bisa.
    // Nama field berawalan "batal" agar tidak bentrok dengan field 'alasan' milik form reschedule di halaman yang sama.
    $bisaBatal = $alasanTidakBisaBatal === null;
    $galatBatal = $errors->hasAny(['pembatalan', 'alasan_batal', 'paham_batal']);
    $sudahBatal = $p->status_pemesanan === 'Dibatalkan';
    $batasBatal = $p->tanggal_acara->copy()->subDays($hMinBatal);
@endphp
<section class="max-w-3xl mx-auto px-4 sm:px-6 py-16 space-y-6">
    <div class="card overflow-hidden">
        <div class="bg-burgundy text-white text-center px-6 py-8">
            <p class="text-xs uppercase tracking-[0.3em] text-gold mb-2">Kode Pemesanan</p>
            <p class="font-mono text-2xl sm:text-3xl font-semibold">{{ $p->kode }}</p>
            <div class="mt-4 flex flex-wrap justify-center gap-2"><x-badge :t="$p->status_pemesanan" /> <x-badge :t="$p->status_pembayaran" /></div>
        </div>
        <div class="p-6 sm:p-10">
            @if ($menungguHarga)
                <div role="status" class="mb-6 rounded-xl border border-gold bg-ivory px-5 py-4">
                    <p class="text-xs font-semibold uppercase tracking-[0.2em] text-burgundy">Menunggu penetapan harga</p>
                    <p class="mt-1 text-sm text-charcoal/80">{{ \App\Models\Pemesanan::PESAN_MENUNGGU_HARGA }}</p>
                </div>
            @endif
            <dl>
                <div class="{{ $baris }}"><dt class="text-charcoal/60">Nama Pemesan</dt><dd class="text-right font-medium">{{ $p->klien->nama }}</dd></div>
                @if ($p->klien->alamat || $p->klien->petaUrl())
                    <div class="{{ $baris }}">
                        <dt class="text-charcoal/60">Alamat Pemesan</dt>
                        <dd class="text-right font-medium">
                            {{ $p->klien->alamat ?: '-' }}
                            @if ($p->klien->petaUrl())<a href="{{ $p->klien->petaUrl() }}" target="_blank" rel="noopener" class="block text-xs font-normal text-burgundy underline">Lihat di peta</a>@endif
                        </dd>
                    </div>
                @endif
                <div class="{{ $baris }}">
                    <dt class="text-charcoal/60">Layanan</dt>
                    <dd class="text-right font-medium">
                        @foreach ($p->detail as $d)
                            <span class="block mb-1.5 last:mb-0">
                                <span class="block">{{ $d->layanan?->nama ?? 'Layanan dihapus' }} × {{ $d->jumlah }}</span>
                                <span class="block text-xs font-normal text-charcoal/60">{{ rupiah($d->harga_satuan) }} × {{ $d->jumlah }}{{ $d->penyesuaian ? ' ' . $d->penyesuaianTeks() . ' (benefit)' : '' }} = {{ rupiah($d->subtotal) }}</span>
                                @if ($d->custom_request)
                                    <span class="block text-xs font-normal text-charcoal/60 whitespace-pre-line"><span class="font-medium">Custom request:</span> {{ $d->custom_request }}</span>
                                @endif
                                @include('pemesanan._benefit', ['d' => $d, 'tandai' => $menungguHarga])
                            </span>
                        @endforeach
                    </dd>
                </div>
                <div class="{{ $baris }}"><dt class="text-charcoal/60">Tanggal Acara</dt><dd class="text-right font-medium">{{ tgl_long($p->tanggal_acara) }}</dd></div>
                <div class="{{ $baris }}">
                    <dt class="text-charcoal/60">Lokasi Acara</dt>
                    <dd class="text-right font-medium">
                        {{ $p->lokasi_acara }}
                        @if ($p->lokasi_detail)<span class="block text-xs font-normal text-charcoal/60">{{ $p->lokasi_detail }}</span>@endif
                        @if ($p->petaUrl())<a href="{{ $p->petaUrl() }}" target="_blank" rel="noopener" class="block text-xs font-normal text-burgundy underline">Lihat di peta</a>@endif
                    </dd>
                </div>
                {{-- Catatan umum hanya ada di pesanan lama; pesanan baru memakai custom request per layanan. --}}
                @if ($p->catatan)<div class="{{ $baris }}"><dt class="text-charcoal/60">Catatan</dt><dd class="text-right whitespace-pre-line">{{ $p->catatan }}</dd></div>@endif
                @if ($p->diskon > 0)<div class="{{ $baris }}"><dt class="text-charcoal/60">Diskon</dt><dd class="text-right font-medium">− {{ rupiah($p->diskon) }}</dd></div>@endif
                <div class="{{ $baris }}"><dt class="text-charcoal/60">{{ $menungguHarga ? 'Estimasi Biaya (belum final)' : 'Total Biaya' }}</dt><dd class="text-right font-medium">{{ rupiah($p->total_biaya) }}</dd></div>
                <div class="{{ $baris }}"><dt class="text-charcoal/60">Sudah Dibayar</dt><dd class="text-right font-medium text-green-700">{{ rupiah($bayar) }}</dd></div>
                <div class="flex justify-between items-center pt-4"><dt class="font-medium text-burgundy">Sisa Tagihan</dt><dd class="font-serif text-2xl text-burgundy">{{ rupiah($sisa) }}</dd></div>
            </dl>
            @if ($p->petaUrl())
                <p class="mt-5 mb-2 text-xs uppercase tracking-wider text-charcoal/50">Titik Lokasi Acara</p>
                <x-peta-lihat :lat="$p->lokasi_lat" :lng="$p->lokasi_lng" />
            @endif
            @if ($p->status_pemesanan === 'Dibatalkan')
                @if ($bayar > 0)<p class="mt-5 rounded-xl bg-ivory border border-gold/30 p-4 text-xs text-charcoal/70">Pesanan ini dibatalkan. Dana yang sudah dikembalikan kepada Anda: <strong class="text-burgundy">{{ rupiah($kembali) }}</strong>. Untuk pertanyaan seputar pengembalian dana, silakan hubungi kami lewat WhatsApp.</p>@endif
            @elseif ($sisa > 0 && ! $menungguHarga)
                <div class="mt-5 rounded-xl bg-ivory border border-gold/30 p-4 text-xs space-y-1.5">
                    <div class="flex justify-between gap-4"><span class="text-charcoal/60">DP ({{ config('ikes.dp_persen') }}%)</span><span>{{ rupiah($p->dpTarget()) }}@if ($bayar > 0 && $bayar >= $p->dpTarget()) <span class="text-green-700">✓ terpenuhi</span>@endif</span></div>
                    <div class="flex justify-between gap-4"><span class="text-charcoal/60">Batas pelunasan</span><span class="{{ $p->sudahJatuhTempo() ? 'text-red-700 font-semibold' : '' }}">{{ tgl($p->batasPelunasan()) }}@if ($p->sudahJatuhTempo()) · sudah jatuh tempo @endif</span></div>
                </div>
            @endif
        </div>
    </div>

    {{-- Soft-lock: slot tanggal ditahan sementara sampai tenggat. Tampil hanya bagi pesanan yang masih menunggu DP dan belum punya bukti/pembayaran
         (hard-lock). Tenggat ditampilkan dalam WIB; lewat tenggat tanpa pembayaran, pesanan dibatalkan otomatis dan slot dilepas. --}}
    @if ($batasSoftLock)
    <div id="batas-bayar-dp" class="rounded-2xl border border-gold/60 bg-burgundy text-white p-5 sm:p-6 shadow-lg shadow-burgundy/20" role="note" aria-labelledby="judulSoftLock">
        <p id="judulSoftLock" class="text-gold tracking-[0.3em] text-xs uppercase mb-2">Slot Tanggal Dikunci Sementara</p>
        <p class="text-sm text-white/85 leading-relaxed">Slot untuk <strong class="text-gold font-semibold">{{ tgl_long($p->tanggal_acara) }}</strong> ditahan untuk Anda. Kirim konfirmasi pembayaran DP ({{ rupiah($p->dpTarget()) }}) paling lambat:</p>
        <p class="font-serif text-xl sm:text-2xl text-gold mt-2">{{ $batasSoftLock->copy()->timezone('Asia/Jakarta')->translatedFormat('l, j F Y, H:i') }} WIB</p>
        <p class="text-xs text-white/70 leading-relaxed mt-3">Bila batas waktu terlewati tanpa pembayaran atau bukti transfer, pesanan dibatalkan otomatis dan slot tanggal dilepas untuk pelanggan lain. Setelah bukti pembayaran terkirim, slot Anda aman dan tidak dilepas otomatis.</p>
        <a href="#konfirmasi-pembayaran" class="inline-block mt-4 text-xs font-medium text-gold underline underline-offset-4">Kirim bukti pembayaran DP</a>
    </div>
    @endif

    @if ($adaGalatVa && ! ($bisaKirim && $vaTersedia))
    <div role="alert" class="rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3">
        <p class="font-semibold">Virtual Account belum dapat dibuat</p>
        <p class="mt-0.5">{{ $errors->first('va') ?: ($errors->first('jenis_va') ?: $errors->first('bank_va')) }}</p>
    </div>
    @endif

    {{-- Checklist kesiapan acara: progress bar dan lini masa tahapan (baca-saja; dikelola tim kami). --}}
    @include('client._lini-masa', ['kesiapan' => $kesiapan])

    {{-- Kotak diskusi pesanan (5D): riwayat pesan dengan tim kami dan form pesan baru. Partial: client/_diskusi-pesanan.blade.php --}}
    @include('client._diskusi-pesanan')

    @if ($p->pembayaran->isNotEmpty())
    <div class="card overflow-hidden">
        <div class="px-6 py-4 border-b border-gold/20"><h2 class="font-serif text-lg text-burgundy">Riwayat Pembayaran</h2></div>
        <div class="overflow-x-auto"><table class="tbl"><thead><tr><th>Tanggal</th><th>Jenis</th><th>Metode</th><th class="text-right">Nominal</th></tr></thead><tbody>
            @foreach ($p->pembayaran as $x)<tr><td>{{ tgl($x->tanggal_bayar) }}</td><td>{{ $x->jenis_pembayaran }}</td><td>{{ $x->metode_bayar }}@if ($x->kanal) <span class="text-xs text-charcoal/60">({{ $x->kanal }})</span>@endif</td><td class="text-right">{{ rupiah($x->nominal) }}</td></tr>@endforeach
        </tbody></table></div>
    </div>
    @endif

    {{-- Pembayaran Virtual Account otomatis yang sedang ditinjau tim kami atau sudah dikembalikan (baca-saja; tanpa catatan internal admin).
         Di luar $bisaKirim agar pelanggan yang sudah membayar tetap mendapat kabar walau pesanan tidak lagi bisa ditagih. --}}
    @foreach ($vaDitinjau as $vt)
        @if ($vt->status === \App\Models\TransaksiPembayaran::DIKEMBALIKAN)
            <div role="status" class="rounded-xl border border-green-200 bg-green-50 px-5 py-4 text-sm text-green-800">
                <p class="font-semibold">Dana Virtual Account dikembalikan</p>
                <p class="mt-0.5 text-xs leading-relaxed">Pembayaran {{ rupiah($vt->nominal) }} lewat Virtual Account {{ $vt->bank }} (order {{ $vt->order_id }}) sudah dikembalikan kepada Anda{{ $vt->tanggal_dikembalikan ? ' pada ' . tgl($vt->tanggal_dikembalikan) : '' }}. Bila ada pertanyaan, hubungi kami lewat WhatsApp.</p>
            </div>
        @else
            <div role="status" class="rounded-xl border border-gold bg-ivory px-5 py-4">
                <p class="text-xs font-semibold uppercase tracking-[0.2em] text-burgundy">Pembayaran sedang ditinjau</p>
                <p class="mt-1 text-sm text-charcoal/80">Pembayaran {{ rupiah($vt->nominal) }} lewat Virtual Account {{ $vt->bank }} (order {{ $vt->order_id }}) sudah kami terima dan sedang ditinjau tim kami. Anda tidak perlu membayar lagi. Hasilnya akan kami kabarkan; untuk pertanyaan, hubungi kami lewat <a href="{{ $p->waTanyaUrl() }}" target="_blank" rel="noopener" class="text-burgundy underline">WhatsApp</a>.</p>
            </div>
        @endif
    @endforeach

    @if ($riwayatK->isNotEmpty() || $bisaKirim || $errors->has('konfirmasi'))
    <div id="konfirmasi-pembayaran" class="card overflow-hidden scroll-mt-28">
        <div class="px-6 py-4 border-b border-gold/20">
            <h2 class="font-serif text-lg text-burgundy">Konfirmasi Pembayaran</h2>
            <p class="text-xs text-charcoal/60 mt-1">Sudah transfer? Kirim bukti pembayaran di sini. Status pembayaran baru berubah setelah tim kami memverifikasinya.</p>
        </div>

        @if ($errors->has('konfirmasi'))
            <div role="alert" class="mx-6 mt-6 rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3">
                <p class="font-semibold">Konfirmasi belum terkirim</p>
                <p class="mt-0.5">{{ $errors->first('konfirmasi') }}</p>
            </div>
        @elseif ($adaGalat)
            <div role="alert" class="mx-6 mt-6 rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3">
                <p class="font-semibold">Konfirmasi belum terkirim</p>
                <p class="mt-0.5">Periksa kembali isian yang ditandai di bawah, lalu kirim ulang.</p>
            </div>
        @endif

        @if ($menunggu)
            <div class="mx-6 mt-6 rounded-xl bg-ivory border border-gold/40 px-4 py-3 text-sm text-charcoal/80">
                <p class="font-semibold text-burgundy">Menunggu verifikasi admin</p>
                <p class="mt-0.5 text-xs leading-relaxed">Konfirmasi {{ $menunggu->jenis_pembayaran }} sebesar {{ rupiah($menunggu->nominal) }} sudah kami terima. Formulir baru dapat diisi lagi setelah konfirmasi ini diproses.</p>
            </div>
        @elseif ($kTerakhir && $kTerakhir->status === \App\Models\KonfirmasiPembayaran::DITOLAK && $bisaKirim)
            <div class="mx-6 mt-6 rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-800">
                <p class="font-semibold">Konfirmasi terakhir Anda ditolak</p>
                <p class="mt-0.5 text-xs leading-relaxed">Alasan dapat dilihat pada riwayat di bawah. Silakan perbaiki lalu kirim konfirmasi baru.</p>
            </div>
        @endif

        @if ($bisaKirim)
        {{-- Instruksi Virtual Account statis (config/pembayaran.php); hanya informasi, di luar form konfirmasi. --}}
        {{-- VA otomatis (gateway) hanya bila gateway aktif; VA statis, QRIS, dan form konfirmasi manual di bawah tidak berubah. --}}
        @if ($vaTersedia)
            <x-va-dinamis :p="$p" :va-aktif="$vaAktif" :kurang-dp="$kurangDp" :nominal-dp="$nominalDp" :sisa="$sisa" />
        @endif
        <x-va-statis :p="$p" />
        <form id="formKonfirmasi" method="POST" action="{{ route('pemesanan.konfirmasi.store', $p) }}" enctype="multipart/form-data" class="p-6 space-y-4" novalidate>
            @csrf
            @if (config('ikes.rekening.nomor'))
                <div class="rounded-xl bg-ivory border border-gold/30 p-4 text-xs space-y-1">
                    <p class="font-semibold text-burgundy">Rekening transfer manual</p>
                    <p class="text-charcoal/80">{{ config('ikes.rekening.bank') }} <span class="font-mono font-semibold">{{ config('ikes.rekening.nomor') }}</span>@if (config('ikes.rekening.atas_nama')) a.n. {{ config('ikes.rekening.atas_nama') }}@endif</p>
                </div>
            @endif

            @php
                $qrisCfg = config('pembayaran.qris', []);
                $qrisGambar = $qrisCfg['gambar'] ?? 'images/qris.jpeg';
                $qrisUrl = asset(ltrim($qrisGambar, '/'));
                $nominalAwalQris = (int) old('nominal', $jenisAwal === 'DP' ? $nominalDp : $sisa);
            @endphp
            <div id="boxQris" class="hidden rounded-xl bg-ivory border border-gold/40 p-4 sm:p-5 space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-gold/20 pb-3">
                    <div>
                        <p class="text-xs uppercase tracking-wider text-charcoal/50">Pembayaran QRIS</p>
                        <p class="font-semibold text-burgundy text-sm">{{ $qrisCfg['nama_merchant'] ?? 'Shop' }}@if (!empty($qrisCfg['nmid'])) <span class="font-normal text-charcoal/70">· NMID: <span class="font-mono">{{ $qrisCfg['nmid'] }}</span></span>@endif</p>
                    </div>
                    <div class="text-left sm:text-right">
                        <p class="text-[11px] text-charcoal/50">Nominal dibayar</p>
                        <p id="qris_nominal_tampil" class="font-semibold text-burgundy text-sm">{{ rupiah($nominalAwalQris) }}</p>
                    </div>
                </div>

                <div class="flex flex-col sm:flex-row items-center gap-4">
                    <img src="{{ $qrisUrl }}" alt="Kode QRIS {{ $qrisCfg['nama_merchant'] ?? 'Shop' }}" class="w-44 h-44 object-contain rounded-lg border border-gold/30 bg-white p-2 shrink-0">
                    <div class="space-y-2.5 text-xs text-charcoal/80 w-full">
                        <p class="font-semibold text-burgundy">Langkah pembayaran QRIS:</p>
                        <ol class="list-decimal list-inside space-y-1 text-charcoal/75">
                            <li>Buka aplikasi bank atau dompet digital pendukung QRIS, lalu scan kode QR di samping.</li>
                            <li>Masukkan nominal pembayaran sesuai isian form (saat ini <strong id="qris_nominal_teks">{{ rupiah($nominalAwalQris) }}</strong>) dan selesaikan transaksi.</li>
                            <li>Simpan bukti transaksi, lalu unggah pada kolom <strong>Bukti Transfer</strong> di bawah.</li>
                        </ol>
                        @if (!empty($qrisCfg['catatan']))
                            <p class="text-[11px] text-charcoal/60">{{ $qrisCfg['catatan'] }}</p>
                        @endif
                        <div class="pt-1">
                            <a href="{{ $qrisUrl }}" download="QRIS-{{ \Illuminate\Support\Str::slug($qrisCfg['nama_merchant'] ?? 'Ikes-Gallery') }}.jpg" class="btn btn-o py-2 px-3.5 text-xs inline-flex items-center gap-1.5">
                                Unduh Gambar QRIS
                            </a>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label for="k_jenis" class="lbl">Jenis Pembayaran <span class="text-red-600">*</span></label>
                    <select id="k_jenis" name="jenis_pembayaran" class="inp @error('jenis_pembayaran') !border-red-400 @enderror" required>
                        @if ($kurangDp > 0)<option value="DP" @selected($jenisAwal === 'DP')>DP</option>@endif
                        <option value="Pelunasan" @selected($jenisAwal === 'Pelunasan' || $kurangDp <= 0)>Pelunasan</option>
                    </select>
                    @error('jenis_pembayaran')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="k_kanal" class="lbl">Kanal Pembayaran <span class="text-red-600">*</span></label>
                    <select id="k_kanal" name="kanal" class="inp @error('kanal') !border-red-400 @enderror" required>
                        @foreach (\App\Models\Pembayaran::KANAL as $kn)<option value="{{ $kn }}" @selected(old('kanal', \App\Models\Pembayaran::KANAL_MANUAL) === $kn)>{{ $kn }}</option>@endforeach
                    </select>
                    @error('kanal')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label for="k_nominal" class="lbl">Nominal (Rp) <span class="text-red-600">*</span></label>
                    <input id="k_nominal" name="nominal" type="number" min="1" max="{{ $sisa }}" step="1" inputmode="numeric" value="{{ old('nominal', $jenisAwal === 'DP' ? $nominalDp : $sisa) }}" class="inp @error('nominal') !border-red-400 @enderror" required>
                    <p id="k_hint_nominal" class="mt-1 text-[11px] text-charcoal/50">@if ($kurangDp > 0)DP minimal {{ rupiah($kurangDp) }} ({{ config('ikes.dp_persen') }}% dari total). @endif Pelunasan harus sama dengan sisa tagihan {{ rupiah($sisa) }}.</p>
                    @error('nominal')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="k_tanggal" class="lbl">Tanggal Pembayaran <span class="text-red-600">*</span></label>
                    <input id="k_tanggal" name="tanggal_bayar" type="date" min="{{ $tglMin }}" max="{{ $tglMaks }}" value="{{ old('tanggal_bayar', $tglMaks) }}" class="inp @error('tanggal_bayar') !border-red-400 @enderror" required>
                    @error('tanggal_bayar')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>

            <div>
                <label for="k_referensi" class="lbl">Nomor Referensi / Virtual Account <span class="text-charcoal/40 font-normal">(wajib bila tanpa bukti)</span></label>
                <input id="k_referensi" name="referensi" maxlength="60" value="{{ old('referensi') }}" placeholder="Contoh: 8077 1234 5678" class="inp @error('referensi') !border-red-400 @enderror">
                @error('referensi')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>

            <div>
                <label for="k_bukti" class="lbl">Bukti Transfer <span id="k_hint_bukti" class="text-charcoal/40 font-normal">(wajib untuk Transfer Manual · JPG/PNG/WEBP, maks 4 MB)</span></label>
                <input id="k_bukti" name="bukti_transfer" type="file" accept="image/jpeg,image/png,image/webp" class="inp @error('bukti_transfer') !border-red-400 @enderror">
                @if ($adaGalat)<p class="mt-1 text-[11px] text-charcoal/50">Pilih ulang file bukti Anda; file tidak dapat dipertahankan setelah halaman dimuat ulang.</p>@endif
                @error('bukti_transfer')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>

            <div>
                <label for="k_catatan" class="lbl">Pesan Tambahan <span class="text-charcoal/40 font-normal">(opsional)</span></label>
                <input id="k_catatan" name="catatan" maxlength="255" value="{{ old('catatan') }}" placeholder="Contoh: Transfer atas nama Budi" class="inp @error('catatan') !border-red-400 @enderror">
                @error('catatan')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>

            <button type="submit" class="btn btn-p w-full py-3 border border-gold/40">Kirim Konfirmasi Pembayaran</button>
        </form>
        @endif

        @if ($riwayatK->isNotEmpty())
        <div class="{{ $bisaKirim || $menunggu ? 'border-t border-gold/20 mt-2' : '' }}">
            <p class="px-6 pt-5 text-xs uppercase tracking-wider text-charcoal/50">Riwayat Konfirmasi</p>
            <ul class="divide-y divide-gray-100">
                @foreach ($riwayatK as $x)
                <li class="px-6 py-4 text-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="font-medium text-burgundy">{{ $x->jenis_pembayaran }} · {{ rupiah($x->nominal) }}</p>
                            <p class="text-xs text-charcoal/60 mt-0.5">{{ $x->kanal }} · dibayar {{ tgl($x->tanggal_bayar) }} · dikirim {{ tgl($x->created_at) }}</p>
                        </div>
                        <x-badge :t="$x->status" />
                    </div>
                    @if ($x->referensi || $x->catatan || $x->bukti_transfer)
                        <div class="mt-2 text-xs text-charcoal/70 space-y-0.5">
                            @if ($x->referensi)<p><span class="text-charcoal/50">Referensi:</span> {{ $x->referensi }}</p>@endif
                            @if ($x->catatan)<p class="whitespace-pre-line"><span class="text-charcoal/50">Pesan:</span> {{ $x->catatan }}</p>@endif
                            @if ($x->bukti_transfer)<p><span class="text-charcoal/50">Bukti:</span> terlampir</p>@endif
                        </div>
                    @endif
                    @if ($x->status === \App\Models\KonfirmasiPembayaran::DITOLAK)
                        <div class="mt-3 rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-xs text-red-800">
                            <p class="font-semibold">Alasan penolakan</p>
                            <p class="mt-0.5 whitespace-pre-line">{{ $x->alasan_tolak ?: '-' }}</p>
                        </div>
                    @elseif ($x->status === \App\Models\KonfirmasiPembayaran::DITERIMA)
                        <p class="mt-3 rounded-xl bg-green-50 border border-green-200 px-4 py-2.5 text-xs text-green-800">Sudah diverifikasi{{ $x->diverifikasi_pada ? ' pada ' . tgl($x->diverifikasi_pada) : '' }} dan tercatat di Riwayat Pembayaran.</p>
                    @endif
                </li>
                @endforeach
            </ul>
        </div>
        @endif
    </div>
    @endif

    @if ($p->reschedule->isNotEmpty())
    <div class="card overflow-hidden">
        <div class="px-6 py-4 border-b border-gold/20"><h2 class="font-serif text-lg text-burgundy">Perubahan Tanggal Acara</h2></div>
        <div class="overflow-x-auto"><table class="tbl"><thead><tr><th>Diubah</th><th>Tanggal Lama</th><th>Tanggal Baru</th><th>Alasan</th></tr></thead><tbody>
            @foreach ($p->reschedule as $x)<tr><td>{{ tgl($x->created_at) }}</td><td>{{ tgl($x->tanggal_lama) }}</td><td>{{ tgl($x->tanggal_baru) }}</td><td>{{ $x->alasan }}</td></tr>@endforeach
        </tbody></table></div>
    </div>
    @endif

    {{-- Ajukan Reschedule: pelanggan meminta pindah tanggal acara. Hanya mencatat permintaan (tanggal acara tidak berubah sampai
         admin menyetujui). Form hanya untuk pesanan yang layak (lihat PengajuanRescheduleService::alasanTidakBisa); riwayat selalu tampil. --}}
    @if ($riwayatR->isNotEmpty() || $p->masihBerjalan() || $galatReschedule)
    <div id="ajukan-reschedule" class="card overflow-hidden scroll-mt-28">
        <div class="px-6 py-4 border-b border-gold/20">
            <h2 class="font-serif text-lg text-burgundy">Ajukan Reschedule</h2>
            <p class="text-xs text-charcoal/60 mt-1">Ingin memindahkan tanggal acara? Ajukan di sini. Tanggal acara Anda baru berubah setelah tim kami menyetujui pengajuan.</p>
        </div>

        @if ($galatReschedule)
            <div role="alert" class="mx-6 mt-6 rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3">
                <p class="font-semibold">Pengajuan belum terkirim</p>
                <p class="mt-0.5">{{ $errors->has('reschedule') ? $errors->first('reschedule') : 'Periksa kembali isian yang ditandai di bawah, lalu kirim ulang.' }}</p>
            </div>
        @endif

        {{-- Keputusan terakhir admin atas pengajuan (bila tidak ada yang menunggu): ringkasan menonjol di atas form/penjelasan; rinciannya ada di riwayat. --}}
        @php $rTerakhir = $riwayatR->first(); @endphp
        @if (! $rMenunggu && $rTerakhir && $rTerakhir->status === \App\Models\PengajuanReschedule::DITOLAK)
            <div class="mx-6 mt-6 rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-800">
                <p class="font-semibold">Pengajuan terakhir Anda ditolak</p>
                <p class="mt-0.5 text-xs leading-relaxed">Tanggal acara Anda saat ini: {{ tgl_long($p->tanggal_acara) }}. Alasan dari tim kami ada pada riwayat di bawah.</p>
            </div>
        @elseif (! $rMenunggu && $rTerakhir && $rTerakhir->status === \App\Models\PengajuanReschedule::DISETUJUI)
            <div class="mx-6 mt-6 rounded-xl bg-green-50 border border-green-200 px-4 py-3 text-sm text-green-800">
                <p class="font-semibold">Pengajuan terakhir Anda disetujui</p>
                <p class="mt-0.5 text-xs leading-relaxed">Tanggal acara Anda saat ini: {{ tgl_long($p->tanggal_acara) }}.</p>
            </div>
        @endif

        @if ($rMenunggu)
            <div class="mx-6 mt-6 mb-2 rounded-xl bg-ivory border border-gold/40 px-4 py-3 text-sm text-charcoal/80">
                <p class="font-semibold text-burgundy">Menunggu tanggapan tim kami</p>
                <p class="mt-0.5 text-xs leading-relaxed">Pengajuan pindah ke {{ tgl_long($rMenunggu->tanggal_baru) }} sudah kami terima. Pengajuan baru dapat dikirim setelah pengajuan ini diproses.</p>
            </div>
        @elseif ($bisaReschedule)
            <form id="formReschedule" method="POST" action="{{ route('pemesanan.reschedule.store', $p) }}" class="p-6 space-y-4" novalidate>
                @csrf
                <div class="rounded-xl bg-ivory border border-gold/30 p-4 text-xs space-y-1.5">
                    <div class="flex justify-between gap-4"><span class="text-charcoal/60">Tanggal acara saat ini</span><span class="font-medium">{{ tgl_long($p->tanggal_acara) }}</span></div>
                    <div class="flex justify-between gap-4"><span class="text-charcoal/60">Tanggal baru yang dapat dipilih</span><span>{{ tgl($jendelaReschedule[0]) }} – {{ tgl($jendelaReschedule[1]) }}</span></div>
                </div>

                <div>
                    <label for="r_tanggal" class="lbl">Tanggal Baru <span class="text-red-600">*</span></label>
                    <input id="r_tanggal" name="tanggal_baru" type="date" min="{{ $jendelaReschedule[0]->toDateString() }}" max="{{ $jendelaReschedule[1]->toDateString() }}" value="{{ old('tanggal_baru') }}" class="inp @error('tanggal_baru') !border-red-400 @enderror" required>
                    <p class="mt-1 text-[11px] text-charcoal/50">Tanggal yang kuotanya sudah penuh tidak dapat dipilih; kami akan memberi tahu bila tanggal pilihan Anda penuh.</p>
                    @error('tanggal_baru')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>

                <div>
                    <label for="r_alasan" class="lbl">Alasan Reschedule <span class="text-red-600">*</span></label>
                    <textarea id="r_alasan" name="alasan" rows="4" minlength="10" maxlength="500" placeholder="Ceritakan singkat alasan Anda memindahkan tanggal acara" class="inp @error('alasan') !border-red-400 @enderror" required>{{ old('alasan') }}</textarea>
                    <p class="mt-1 text-[11px] text-charcoal/50">Minimal 10 dan maksimal 500 karakter.</p>
                    @error('alasan')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>

                <button type="submit" class="btn btn-p w-full py-3 border border-gold/40">Kirim Pengajuan Reschedule</button>
            </form>
        @elseif ($p->masihBerjalan() && ! $errors->has('reschedule'))
            <p class="mx-6 mt-6 mb-2 rounded-xl bg-ivory border border-gold/30 px-4 py-3 text-xs leading-relaxed text-charcoal/70">{{ $alasanTidakBisaReschedule }}</p>
        @endif

        @if ($riwayatR->isNotEmpty())
        <div class="{{ $rMenunggu || $bisaReschedule ? 'border-t border-gold/20 mt-2' : '' }}">
            <p class="px-6 pt-5 text-xs uppercase tracking-wider text-charcoal/50">Riwayat Pengajuan</p>
            <ul class="divide-y divide-gray-100">
                @foreach ($riwayatR as $x)
                <li class="px-6 py-4 text-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="font-medium text-burgundy">{{ tgl($x->tanggal_lama) }} → {{ tgl($x->tanggal_baru) }}</p>
                            <p class="text-xs text-charcoal/60 mt-0.5">Diajukan {{ tgl($x->created_at) }}</p>
                        </div>
                        <x-badge :t="$x->status" />
                    </div>
                    <p class="mt-2 text-xs text-charcoal/70 whitespace-pre-line"><span class="text-charcoal/50">Alasan:</span> {{ $x->alasan }}</p>
                    @if ($x->status === \App\Models\PengajuanReschedule::DITOLAK)
                        <div class="mt-3 rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-xs text-red-800">
                            <p class="font-semibold">Alasan penolakan</p>
                            <p class="mt-0.5 whitespace-pre-line">{{ $x->catatan_admin ?: '-' }}</p>
                        </div>
                    @elseif ($x->status === \App\Models\PengajuanReschedule::DISETUJUI)
                        <div class="mt-3 rounded-xl bg-green-50 border border-green-200 px-4 py-2.5 text-xs text-green-800">
                            <p>Pengajuan disetujui{{ $x->diproses_pada ? ' pada ' . tgl($x->diproses_pada) : '' }}. Tanggal acara dipindahkan ke {{ tgl_long($x->tanggal_baru) }}.</p>
                            @if ($x->catatan_admin)<p class="mt-0.5 whitespace-pre-line">{{ $x->catatan_admin }}</p>@endif
                        </div>
                    @endif
                </li>
                @endforeach
            </ul>
        </div>
        @endif
    </div>
    @endif

    {{-- Pembatalan mandiri: form hanya saat semua syarat terpenuhi (lihat PembatalanMandiriService::alasanTidakBisa); selain itu penjelasan,
         dan untuk pesanan Dibatalkan ringkasan alasan dan waktunya (WIB). Seluruh isi dari pengguna dicetak dengan {{ }} (ter-escape). --}}
    <div id="batalkan-pesanan" class="card overflow-hidden scroll-mt-28">
        <div class="px-6 py-4 border-b border-gold/20">
            <h2 class="font-serif text-lg text-burgundy">Batalkan Pesanan</h2>
            <p class="text-xs text-charcoal/60 mt-1">Pesanan dapat dibatalkan sendiri paling lambat H-{{ $hMinBatal }} sebelum acara, selama persiapan belum berjalan dan tidak ada pengajuan reschedule yang menunggu.</p>
        </div>

        @if ($galatBatal)
            <div role="alert" class="mx-6 mt-6 rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3">
                <p class="font-semibold">Pembatalan belum berhasil</p>
                <p class="mt-0.5">{{ $errors->has('pembatalan') ? $errors->first('pembatalan') : 'Periksa kembali isian yang ditandai di bawah, lalu kirim ulang.' }}</p>
            </div>
        @endif

        @if ($sudahBatal)
            <div class="p-6 space-y-4">
                <div class="rounded-xl bg-burgundy text-white px-5 py-4">
                    <p class="text-xs uppercase tracking-[0.25em] text-gold">Status</p>
                    <p class="font-serif text-xl mt-1">Pesanan ini telah dibatalkan{{ $p->dibatalkan_oleh === \App\Models\Pemesanan::DIBATALKAN_PELANGGAN ? ' atas permintaan Anda' : ($p->dibatalkan_oleh === \App\Models\Pemesanan::DIBATALKAN_SISTEM ? ' otomatis karena batas waktu pembayaran DP terlewati' : '') }}</p>
                </div>
                @if ($p->dibatalkan_pada || $p->alasan_batal)
                    <dl class="text-sm">
                        @if ($p->dibatalkan_pada)
                            <div class="{{ $baris }}"><dt class="text-charcoal/60">Waktu pembatalan</dt><dd class="text-right font-medium">{{ $p->dibatalkan_pada->copy()->timezone('Asia/Jakarta')->translatedFormat('l, j F Y, H:i') }} WIB</dd></div>
                        @endif
                        @if ($p->alasan_batal)
                            <div class="{{ $baris }}"><dt class="text-charcoal/60">Alasan pembatalan</dt><dd class="text-right whitespace-pre-line">{{ $p->alasan_batal }}</dd></div>
                        @endif
                    </dl>
                @endif
                <p class="text-xs text-charcoal/60 leading-relaxed">Tanggal acara {{ tgl_long($p->tanggal_acara) }} sudah dilepas dari jadwal kami.@if ($bayar > 0) Untuk pertanyaan seputar dana yang sudah dibayarkan, silakan hubungi kami lewat WhatsApp.@endif</p>
            </div>
        @elseif ($bisaBatal)
            <form id="formBatal" method="POST" action="{{ route('pemesanan.batal.store', $p) }}" class="p-6 space-y-4" novalidate
                  onsubmit="return confirm('Yakin ingin membatalkan pesanan ini? Pembatalan bersifat final dan tidak dapat dibatalkan kembali.');">
                @csrf
                <div class="rounded-xl bg-ivory border border-gold/30 p-4 text-xs space-y-1.5">
                    <div class="flex justify-between gap-4"><span class="text-charcoal/60">Tanggal acara</span><span class="font-medium">{{ tgl_long($p->tanggal_acara) }}</span></div>
                    <div class="flex justify-between gap-4"><span class="text-charcoal/60">Batas pembatalan mandiri (H-{{ $hMinBatal }})</span><span>{{ tgl_long($batasBatal) }}</span></div>
                </div>
                <p class="text-xs text-charcoal/70 leading-relaxed">Pembatalan bersifat final: pesanan berubah menjadi <strong>Dibatalkan</strong> dan tanggal acara dilepas untuk pelanggan lain. Bila Anda sudah membayar, perlakuan dana ditetapkan tim kami dan dapat ditanyakan lewat WhatsApp.</p>

                <div>
                    <label for="b_alasan" class="lbl">Alasan Pembatalan <span class="text-red-600">*</span></label>
                    <textarea id="b_alasan" name="alasan_batal" rows="4" minlength="{{ \App\Services\PembatalanMandiriService::ALASAN_MIN }}" maxlength="{{ \App\Services\PembatalanMandiriService::ALASAN_MAKS }}" placeholder="Ceritakan singkat alasan Anda membatalkan pesanan" class="inp @error('alasan_batal') !border-red-400 @enderror" required>{{ old('alasan_batal') }}</textarea>
                    <p class="mt-1 text-[11px] text-charcoal/50">Minimal {{ \App\Services\PembatalanMandiriService::ALASAN_MIN }} dan maksimal {{ \App\Services\PembatalanMandiriService::ALASAN_MAKS }} karakter.</p>
                    @error('alasan_batal')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>

                <div>
                    <label for="b_paham" class="flex items-start gap-2.5 text-sm text-charcoal/80">
                        <input id="b_paham" name="paham_batal" type="checkbox" value="1" class="mt-1 rounded border-gray-300" @checked(old('paham_batal')) required>
                        <span>Saya memahami bahwa pembatalan ini bersifat final dan tanggal acara akan dilepas.</span>
                    </label>
                    @error('paham_batal')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>

                <button type="submit" class="btn btn-p w-full py-3 border border-gold/40">Batalkan Pesanan Saya</button>
            </form>
        @else
            <div class="p-6 space-y-4">
                <p class="rounded-xl bg-ivory border border-gold/30 px-4 py-3 text-xs leading-relaxed text-charcoal/70">{{ $alasanTidakBisaBatal }}</p>
                @if ($p->masihBerjalan())
                    <a href="{{ $p->waTanyaUrl() }}" target="_blank" rel="noopener" class="btn btn-o w-full py-3 text-sm">💬 Hubungi Admin via WhatsApp</a>
                @endif
            </div>
        @endif
    </div>

    {{-- Testimoni yang sudah dikirim untuk pesanan ini: status dan artinya bagi pelanggan, beserta isi yang ia tulis. --}}
    @if ($p->testimoni)
        <x-status-testimoni :t="$p->testimoni" detail class="card p-6 sm:p-8" />
    @endif

    {{-- Perubahan pesanan tidak dilakukan sendiri oleh pelanggan: ia memengaruhi jadwal, ketersediaan, dan tagihan, jadi
         dikonsultasikan dengan owner. Setiap tombol membuka WhatsApp dengan pesan berisi kode, nama pemesan, dan tanggal acara. --}}
    <div class="card p-6 sm:p-8">
        <h2 class="font-serif text-lg text-burgundy">Ingin Mengubah Pesanan?</h2>
        @if ($p->masihBerjalan())
            <p class="text-sm text-charcoal/70 mt-2 leading-relaxed">Perubahan paket, tanggal, lokasi, atau rincian tidak dapat dilakukan langsung dari halaman ini. Konsultasikan dengan tim kami lewat WhatsApp; pesan akan terisi otomatis dengan kode pesanan, nama pemesan, dan tanggal acara.</p>
            <div class="mt-4 grid sm:grid-cols-2 gap-3">
                @foreach (\App\Models\Pemesanan::JENIS_PERUBAHAN as $jenis => $label)
                    <a href="{{ $p->waUbahUrl($jenis) }}" target="_blank" rel="noopener" class="btn btn-o py-3 text-sm">💬 {{ $label }}</a>
                @endforeach
            </div>
        @else
            <p class="text-sm text-charcoal/70 mt-2 leading-relaxed">Pesanan ini sudah {{ $p->status_pemesanan === 'Dibatalkan' ? 'dibatalkan' : 'selesai' }} sehingga tidak dapat diubah. Untuk pertanyaan lain, hubungi kami lewat WhatsApp.</p>
        @endif
    </div>

    <div class="flex flex-col sm:flex-row gap-3">
        <a href="{{ $p->waTanyaUrl() }}" target="_blank" rel="noopener" class="btn btn-p flex-1 py-3.5 border border-gold/40">💬 Tanya via WhatsApp</a>
        @if ($layakTestimoni)
            <a href="{{ route('testimoni', ['kode' => $p->kode]) }}" class="btn btn-p flex-1 py-3.5 border border-gold/40">✍️ Beri Testimoni</a>
        @endif
        <a href="{{ route('pemesanan.cek') }}" class="btn btn-o flex-1 py-3.5">Semua Pesanan Saya</a>
    </div>
</section>
@endsection
@if ($adaGalat || $bisaKirim)
@push('scripts')
<script>
(() => {
    @if ($adaGalat)
    document.getElementById('konfirmasi-pembayaran')?.scrollIntoView({ block: 'start' });
    @endif
    const f = document.getElementById('formKonfirmasi');
    if (!f) return;
    const jenis = f.elements.jenis_pembayaran, nom = f.elements.nominal, kanal = f.elements.kanal, hint = document.getElementById('k_hint_bukti');
    const boxQris = document.getElementById('boxQris');
    const qrisNomTampil = document.getElementById('qris_nominal_tampil');
    const qrisNomTeks = document.getElementById('qris_nominal_teks');
    const nominalDp = {{ (int) $nominalDp }}, nominalLunas = {{ (int) $sisa }};
    const va = @json(\App\Models\Pembayaran::KANAL_VA), qris = @json(\App\Models\Pembayaran::KANAL_QRIS);
    const fmtRp = (val) => 'Rp' + Number(val || 0).toLocaleString('id-ID');
    const sinkronNominalQris = () => {
        const formatted = fmtRp(nom.value);
        if (qrisNomTampil) qrisNomTampil.textContent = formatted;
        if (qrisNomTeks) qrisNomTeks.textContent = formatted;
    };
    jenis.addEventListener('change', () => {
        nom.value = jenis.value === 'DP' ? nominalDp : nominalLunas;
        sinkronNominalQris();
    });
    nom.addEventListener('input', sinkronNominalQris);
    const ubahKanal = () => {
        if (kanal.value === va) {
            hint.textContent = '(opsional bila nomor referensi diisi · JPG/PNG/WEBP, maks 4 MB)';
        } else if (kanal.value === qris) {
            hint.textContent = '(wajib untuk QRIS · JPG/PNG/WEBP, maks 4 MB)';
        } else {
            hint.textContent = '(wajib untuk Transfer Manual · JPG/PNG/WEBP, maks 4 MB)';
        }
        if (boxQris) {
            boxQris.classList.toggle('hidden', kanal.value !== qris);
        }
        sinkronNominalQris();
    };
    kanal.addEventListener('change', ubahKanal);
    ubahKanal();
})();
</script>
@endpush
@endif
@if ($adaGalatVa)
@push('scripts')
<script>document.getElementById('va-dinamis')?.scrollIntoView({ block: 'start' });</script>
@endpush
@endif
@if ($galatReschedule)
@push('scripts')
<script>document.getElementById('ajukan-reschedule')?.scrollIntoView({ block: 'start' });</script>
@endpush
@endif
@if ($errors->has('isi_diskusi'))
@push('scripts')
<script>document.getElementById('diskusi-pesanan')?.scrollIntoView({ block: 'start' });</script>
@endpush
@endif
@if ($galatBatal)
@push('scripts')
<script>document.getElementById('batalkan-pesanan')?.scrollIntoView({ block: 'start' });</script>
@endpush
@endif