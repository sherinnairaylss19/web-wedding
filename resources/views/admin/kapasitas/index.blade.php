@extends('layouts.admin')
@section('judul', 'Kapasitas Tanggal')
@section('content')
{{-- Keterisian kuota per tanggal mendatang + pengaturan kapasitas khusus per tanggal (5B-admin). Data: KapasitasTanggalService::daftarKeterisian().
     Tanpa pengaturan, setiap tanggal memakai kapasitas bawaan ($maksBawaan, config ikes.pemesanan.maks_per_tanggal). Semua nilai memakai {{ }} (ter-escape). --}}
<div class="grid lg:grid-cols-3 gap-6 items-start">
    <div class="lg:col-span-2 space-y-6">
        <div class="card overflow-hidden">
            <div class="px-6 py-4 border-b border-gold/20">
                <h2 class="font-serif text-lg text-burgundy">Keterisian Kuota per Tanggal</h2>
                <p class="text-xs text-charcoal/60 mt-0.5">Tanggal mendatang yang sudah punya pesanan atau kapasitas khusus. Tanggal lain memakai kapasitas bawaan ({{ $maksBawaan }} slot).</p>
            </div>
            @if (count($keterisian) === 0)
                <p class="p-6 text-sm text-charcoal/50">Belum ada pemesanan atau kapasitas khusus pada tanggal mendatang.</p>
            @else
            <div class="overflow-x-auto"><table class="tbl"><thead><tr><th>Tanggal Acara</th><th>Kapasitas</th><th>Terpakai</th><th>Sisa</th><th>Soft-Lock</th><th>Terkunci</th><th>Catatan</th><th></th></tr></thead><tbody>
                @foreach ($keterisian as $r)
                <tr>
                    <td class="whitespace-nowrap">{{ tgl_long($r['tanggal']) }}</td>
                    <td class="whitespace-nowrap">{{ $r['maks'] }} slot @if ($r['khusus'])<span class="badge b-blue">Khusus</span>@else<span class="text-[10px] text-charcoal/40">bawaan</span>@endif</td>
                    <td>{{ $r['terpakai'] }}</td>
                    <td class="{{ $r['sisa'] > 0 ? 'text-burgundy' : 'text-red-700 font-semibold' }}">{{ $r['sisa'] > 0 ? $r['sisa'] : ($r['maks'] === 0 ? 'Ditutup' : 'Penuh') }}</td>
                    <td>{{ $r['soft_lock'] }}</td>
                    <td>{{ $r['terkunci'] }}@if ($r['lainnya'] > 0)<span class="text-[10px] text-charcoal/50"> (+{{ $r['lainnya'] }} tanpa tenggat)</span>@endif</td>
                    <td class="text-xs text-charcoal/70 max-w-[12rem]">{{ $r['khusus']?->catatan ?: '-' }}</td>
                    <td class="whitespace-nowrap text-right">
                        <a href="{{ route('admin.kapasitas.index', ['tanggal' => $r['tanggal']->toDateString()]) }}#form-kapasitas" class="btn btn-o btn-sm">Atur</a>
                        @if ($r['khusus'])
                        <form method="POST" action="{{ route('admin.kapasitas.destroy', $r['khusus']) }}" class="inline" onsubmit="return confirm('Kembalikan kapasitas tanggal ini ke bawaan ({{ $maksBawaan }} slot)?')">@csrf @method('DELETE')
                            <button type="submit" class="btn btn-o btn-sm !text-red-700 !border-red-300">Reset</button>
                        </form>
                        @endif
                    </td>
                </tr>
                @endforeach
            </tbody></table></div>
            @endif
        </div>
    </div>

    <div class="space-y-6">
        <div id="form-kapasitas" class="card overflow-hidden scroll-mt-28">
            <div class="px-6 py-4 border-b border-gold/20"><h2 class="font-serif text-lg text-burgundy">Atur Kapasitas Tanggal</h2></div>
            <form method="POST" action="{{ route('admin.kapasitas.store') }}" class="p-6 space-y-4">@csrf
                <div><label class="lbl" for="kap_tanggal">Tanggal acara <span class="text-red-600">*</span></label>
                    <input id="kap_tanggal" name="tanggal" type="date" min="{{ $hariIni->toDateString() }}" value="{{ old('tanggal', $tanggalForm) }}" class="inp {{ $errors->has('tanggal') ? '!border-red-400' : '' }}" required></div>
                <div><label class="lbl" for="kap_maks">Kapasitas (maks pemesanan) <span class="text-red-600">*</span></label>
                    <input id="kap_maks" name="maks" type="number" min="0" max="{{ $maksTertinggi }}" step="1" value="{{ old('maks', $khususForm?->maks ?? $maksBawaan) }}" class="inp {{ $errors->has('maks') ? '!border-red-400' : '' }}" required>
                    <p class="text-[11px] text-charcoal/50 mt-1">Bawaan {{ $maksBawaan }}. Isi 0 untuk menutup tanggal bagi pemesanan baru. Tidak boleh lebih kecil dari jumlah pesanan yang sudah menempati tanggal itu.</p></div>
                <div><label class="lbl" for="kap_catatan">Catatan <span class="text-charcoal/40 font-normal">(opsional, internal)</span></label>
                    <input id="kap_catatan" name="catatan" maxlength="255" value="{{ old('catatan', $khususForm?->catatan) }}" class="inp" placeholder="Contoh: Libur panjang, tim tambahan siap"></div>
                <button class="btn btn-p w-full py-3">Simpan Kapasitas</button>
            </form>
        </div>

        <div class="card p-6 text-xs text-charcoal/70 space-y-2">
            <p class="font-medium text-burgundy text-sm">Cara membaca</p>
            <p><strong>Soft-Lock</strong>: pesanan menunggu DP yang slotnya ditahan sementara; dibatalkan otomatis bila bukti DP tidak masuk sebelum tenggat.</p>
            <p><strong>Terkunci</strong>: pesanan yang sudah dibayar, punya bukti pembayaran, atau sudah dikonfirmasi; tidak pernah dilepas otomatis.</p>
            <p>Slot soft-lock yang sudah kedaluwarsa dilepas sebelum angka dihitung, jadi hanya pesanan yang benar-benar menempati tanggal yang dihitung.</p>
        </div>
    </div>
</div>
@endsection
