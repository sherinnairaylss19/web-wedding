@extends('layouts.admin')
@section('judul', 'Kelola Item Tambahan')
@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-5">
    <p class="text-sm text-charcoal/60 max-w-2xl">Katalog add-on berharga. Item aktif dihitung otomatis pada pesanan; harga pesanan yang sudah masuk tidak ikut berubah.</p>
    <button type="button" id="add" class="btn btn-p">＋ Tambah Item</button>
</div>

@if ($daftar->isEmpty())
    <div class="card p-10 text-center text-charcoal/60">Belum ada item tambahan. Klik "Tambah Item" untuk mengisi katalog add-on.</div>
@else
<div class="card overflow-hidden"><div class="overflow-x-auto"><table class="tbl"><thead><tr><th>Nama Item</th><th>Harga</th><th>Tipe Satuan</th><th>Berlaku Untuk</th><th>Urutan</th><th>Status</th><th></th></tr></thead><tbody>
    @foreach ($daftar as $item)
        <tr class="{{ $item->aktif ? '' : 'opacity-60' }}">
            <td class="font-medium text-burgundy">{{ $item->nama }}</td>
            <td class="whitespace-nowrap">{{ rupiah($item->harga) }}</td>
            <td class="whitespace-nowrap">{{ \App\Models\ItemTambahan::SATUAN[$item->satuan] ?? $item->satuan }}</td>
            <td><span class="badge {{ ['Wedding' => 'b-blue', 'Catering' => 'b-green'][$item->kategori] ?? 'b-gray' }}">{{ $item->kategori ?? 'Semua' }}</span></td>
            <td>{{ $item->urutan }}</td>
            <td><span class="badge {{ $item->aktif ? 'b-green' : 'b-gray' }}">{{ $item->aktif ? 'Aktif' : 'Nonaktif' }}</span></td>
            <td class="text-right whitespace-nowrap">
                <button type="button" class="btn btn-o btn-sm js-edit" data-i="{{ json_encode($item->only(['id', 'nama', 'harga', 'satuan', 'kategori', 'urutan', 'aktif'])) }}">Ubah</button>
                <form method="POST" action="{{ route('admin.item-tambahan.aktif', $item) }}" class="inline">@csrf @method('PATCH')<button class="btn btn-o btn-sm">{{ $item->aktif ? 'Nonaktifkan' : 'Aktifkan' }}</button></form>
                <form method="POST" action="{{ route('admin.item-tambahan.destroy', $item) }}" class="inline" onsubmit="return confirm('Hapus item tambahan ini? Pesanan lama tidak terpengaruh.')">@csrf @method('DELETE')<button class="btn btn-r btn-sm">Hapus</button></form>
            </td>
        </tr>
    @endforeach
</tbody></table></div></div>
@endif

<div id="m" class="modal"><div class="bg-white rounded-2xl w-full max-w-md p-6 sm:p-8 relative my-8 border-t-4 border-gold">
    <button type="button" data-close class="absolute top-4 right-5 text-2xl text-charcoal/40 hover:text-burgundy" aria-label="Tutup">×</button>
    <h3 id="mt" class="font-serif text-2xl text-burgundy mb-5">Tambah Item</h3>
    <form id="f" method="POST" action="{{ route('admin.item-tambahan.store') }}" class="space-y-4">@csrf <span id="spoof"></span>
        <input type="hidden" name="form_id" id="form_id">
        <div><label class="lbl" for="nama">Nama Item</label><input name="nama" id="nama" maxlength="{{ \App\Models\Layanan::MAKS_PANJANG_BENEFIT }}" class="inp" required placeholder="Contoh: Live station sate"></div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div><label class="lbl" for="harga">Harga (Rp)</label><input name="harga" id="harga" type="number" min="1" class="inp" required></div>
            <div><label class="lbl" for="satuan">Tipe Satuan</label><select name="satuan" id="satuan" class="inp">@foreach (\App\Models\ItemTambahan::SATUAN as $k => $nama)<option value="{{ $k }}">{{ $nama }}</option>@endforeach</select></div>
            <div><label class="lbl" for="kategori">Berlaku Untuk</label><select name="kategori" id="kategori" class="inp"><option value="">Semua</option><option>Wedding</option><option>Catering</option></select></div>
            <div><label class="lbl" for="urutan">Urutan</label><input name="urutan" id="urutan" type="number" min="0" max="65535" value="0" class="inp"></div>
        </div>
        <p class="text-[11px] text-charcoal/50">Per porsi/box dikalikan jumlah pesanan dan hanya untuk Catering. Nominal tetap ditambahkan sekali.</p>
        <input type="hidden" name="aktif" value="0">
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="aktif" id="aktif" value="1" checked> Aktif (bisa dipilih pelanggan)</label>
        <button class="btn btn-p w-full py-3">Simpan</button>
    </form></div></div>
@endsection
@push('scripts')
<script>
(() => {
    const f = document.getElementById('f'), base = '{{ url('admin/item-tambahan') }}', store = '{{ route('admin.item-tambahan.store') }}';
    const el = id => document.getElementById(id), satuan = el('satuan'), kategori = el('kategori');
    // Item per porsi wajib berkategori Catering (aturan yang sama dengan server).
    function aturKategori() {
        const porsi = satuan.value === 'per_porsi';
        [...kategori.options].forEach(o => o.disabled = porsi && o.value !== 'Catering');
        if (porsi) kategori.value = 'Catering';
    }
    // isi = data item (ubah) atau isian lama yang gagal validasi.
    function buka(id, isi) {
        f.reset();
        el('mt').textContent = id ? 'Ubah Item' : 'Tambah Item';
        f.action = id ? base + '/' + id : store;
        el('spoof').innerHTML = id ? '<input type="hidden" name="_method" value="PUT">' : '';
        el('form_id').value = id || '';
        el('nama').value = isi?.nama ?? '';
        el('harga').value = isi?.harga ?? '';
        satuan.value = isi?.satuan ?? 'tetap';
        kategori.value = isi?.kategori ?? '';
        el('urutan').value = isi?.urutan ?? 0;
        el('aktif').checked = isi ? Number(isi.aktif) === 1 : true;
        aturKategori();
        openModal('m');
    }
    satuan.addEventListener('change', aturKategori);
    el('add').onclick = () => buka(null, null);
    document.querySelectorAll('.js-edit').forEach(b => b.onclick = () => { const i = JSON.parse(b.dataset.i); buka(i.id, i); });
    @if ($errors->any() && array_key_exists('form_id', session()->getOldInput()))
    const lama = @json(session()->getOldInput());
    buka(lama.form_id, lama);
    @endif
})();
</script>
@endpush
