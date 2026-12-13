@extends('layouts.admin')
@section('judul', 'Kelola Katalog Layanan')
@section('content')
<div class="flex justify-end mb-5"><button type="button" id="add" class="btn btn-p">＋ Tambah Layanan</button></div>
<div class="card overflow-hidden"><div class="overflow-x-auto"><table class="tbl"><thead><tr><th>Foto</th><th>Nama Layanan</th><th>Kategori</th><th>Harga</th><th>Status</th><th>Deskripsi</th><th></th></tr></thead><tbody>
    @foreach ($daftar as $l)
        <tr class="{{ $l->aktif ? '' : 'opacity-60' }}"><td><div class="w-14 h-14 rounded-lg img-fallback overflow-hidden">@if ($l->foto_url)<img src="{{ $l->foto_url }}" class="w-full h-full object-cover" onerror="this.remove()">@endif</div></td>
            <td class="font-medium text-burgundy">{{ $l->nama }} @if ($l->label)<span class="badge b-amber ml-1">{{ $l->label }}</span>@endif @if ($l->unggulan)<span class="badge b-blue ml-1" title="Tampil di beranda (urutan {{ $l->urutan }})">★ Beranda #{{ $l->urutan }}</span>@endif</td>
            <td><span class="badge {{ $l->kategori === 'Wedding' ? 'b-blue' : 'b-green' }}">{{ $l->kategori }}</span></td>
            <td class="whitespace-nowrap">@if ($l->harga_mulai_dari)<span class="block text-[10px] uppercase tracking-wide text-gold-dark">Mulai dari</span>@endif @if ($l->ada_diskon)<del class="block text-[11px] text-charcoal/40">{{ rupiah($l->harga_normal) }}</del>@endif{{ rupiah($l->harga) }} <span class="text-xs text-charcoal/50">{{ $l->satuan }}</span>@if ($l->catatan_harga)<span class="block text-[11px] text-charcoal/50 max-w-[12rem] whitespace-normal">{{ $l->catatan_harga }}</span>@endif</td>
            <td><span class="badge {{ $l->aktif ? 'b-green' : 'b-gray' }}">{{ $l->aktif ? 'Aktif' : 'Nonaktif' }}</span></td>
            <td class="max-w-xs text-charcoal/70 text-xs">{{ $l->deskripsi }}@if (count($l->daftar_benefit))<span class="block mt-1 text-[11px] text-burgundy/70">✓ {{ count($l->daftar_benefit) }} benefit termasuk · {{ collect($l->item_benefit)->whereNotNull('harga')->count() }} berharga</span>@endif</td>
            <td class="text-right whitespace-nowrap">
                <button type="button" class="btn btn-o btn-sm js-edit" data-l="{{ json_encode(array_merge($l->only(['id', 'nama', 'kategori', 'deskripsi', 'harga', 'harga_normal', 'satuan', 'tipe_harga', 'catatan_harga', 'label', 'unggulan', 'urutan']), ['benefit' => $l->item_benefit, 'galeri' => $l->fotos->map(fn ($f) => ['id' => $f->id, 'url' => $f->url])->values()])) }}">Ubah</button>
                <form method="POST" action="{{ route('admin.layanan.aktif', $l) }}" class="inline" @if ($l->aktif) onsubmit="return confirm('Sembunyikan layanan ini dari katalog? Pesanan lama tidak terpengaruh.')" @endif>@csrf @method('PATCH')<button class="btn btn-o btn-sm">{{ $l->aktif ? 'Nonaktifkan' : 'Aktifkan' }}</button></form>
                <form method="POST" action="{{ route('admin.layanan.destroy', $l) }}" class="inline" onsubmit="return confirm('Hapus layanan ini dari katalog?')">@csrf @method('DELETE')<button class="btn btn-r btn-sm">Hapus</button></form></td></tr>
    @endforeach
</tbody></table></div></div>

<div id="m" class="modal"><div class="bg-white rounded-2xl w-full max-w-2xl p-6 sm:p-8 relative my-8">
    <button type="button" data-close class="absolute top-4 right-5 text-2xl text-charcoal/40 hover:text-burgundy">×</button>
    <h3 id="mt" class="font-serif text-2xl text-burgundy mb-5">Tambah Layanan</h3>
    <form id="f" method="POST" action="{{ route('admin.layanan.store') }}" enctype="multipart/form-data" class="space-y-4">@csrf <span id="spoof"></span>
        <input type="hidden" name="form_id" id="form_id">
        <div><label class="lbl">Nama Layanan</label><input name="nama" id="nama" class="inp" required></div>
        <div><label class="lbl">Kategori</label><select name="kategori" id="kategori" class="inp"><option>Wedding</option><option>Catering</option></select></div>
        <div><label class="lbl">Deskripsi</label><textarea name="deskripsi" id="deskripsi" rows="3" class="inp resize-none" required></textarea></div>

        <fieldset class="rounded-xl border border-gold/30 bg-ivory/60 p-4 space-y-4">
            <legend class="px-2 text-xs font-semibold uppercase tracking-wide text-burgundy">Harga &amp; Fleksibilitas</legend>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div><label class="lbl">Harga Jual (Rp)</label><input name="harga" id="harga" type="number" min="1" class="inp" required></div>
                <div><label class="lbl">Harga Normal / Coret (opsional)</label><input name="harga_normal" id="harga_normal" type="number" min="1" class="inp" placeholder="Kosongkan bila tanpa diskon"></div>
                <div><label class="lbl">Satuan Harga</label><input name="satuan" id="satuan" list="opsi-satuan" maxlength="30" class="inp" placeholder="/pax, /paket, / porsi (kosong = paket)"><datalist id="opsi-satuan"><option value="/pax"><option value="/paket"><option value="/ porsi"></datalist></div></div>
            <div><label class="lbl">Jenis Harga</label>
                <select name="tipe_harga" id="tipe_harga" class="inp">@foreach (\App\Models\Layanan::TIPE_HARGA as $k => $nama)<option value="{{ $k }}">{{ $nama }}</option>@endforeach</select></div>
            <div><label class="lbl">Catatan Penyesuaian Harga (opsional)</label><input name="catatan_harga" id="catatan_harga" maxlength="255" class="inp" placeholder="Contoh: Bisa disesuaikan jumlah tamu &amp; menu"></div>
            <p class="text-[11px] text-charcoal/50">Harga jual adalah angka yang dipakai untuk menghitung pesanan dan invoice. Harga normal (harus lebih besar dari harga jual) tampil dicoret beserta persen hemat. Harga normal, jenis harga, dan catatan hanya keterangan bagi pelanggan; tidak mengubah perhitungan.</p>
        </fieldset>

        <fieldset class="rounded-xl border border-gold/30 bg-ivory/60 p-4">
            <legend class="px-2 text-xs font-semibold uppercase tracking-wide text-burgundy">Benefit Layanan</legend>
            <div class="hidden sm:flex gap-2 text-[11px] font-medium text-burgundy/70 mb-1">
                <span class="flex-1">Poin benefit</span><span class="w-32">Harga (Rp)</span><span class="w-14">Satuan</span><span class="w-8"></span></div>
            <div id="benefit-list" class="space-y-2"></div>
            <button type="button" id="benefit-add" class="btn btn-o btn-sm mt-3">＋ Tambah Benefit</button>
            <p class="text-[11px] text-charcoal/50 mt-2">Satu poin per baris, mis. "Dekorasi pelaminan 6 meter". Baris kosong dan duplikat dibuang otomatis. Maksimal {{ \App\Models\Layanan::MAKS_BENEFIT }} poin.</p>
            <p class="text-[11px] text-charcoal/50 mt-1">Harga poin boleh dikosongkan (0). Bila pelanggan menghapus poin berharga, subtotal berkurang: Catering dikalikan jumlah porsi, Wedding nominal tetap sekali.</p>
            <p id="benefit-total" class="text-xs font-medium mt-2" aria-live="polite"></p>
        </fieldset>
        <div><label class="lbl">Label (opsional)</label><input name="label" id="label" class="inp" placeholder="Contoh: Terlaris"></div>
        <div class="grid grid-cols-2 gap-4 items-end">
            <label class="flex items-center gap-2 text-sm pb-2.5"><input type="checkbox" name="unggulan" id="unggulan" value="1"> Unggulan di beranda</label>
            <div><label class="lbl">Urutan</label><input name="urutan" id="urutan" type="number" min="0" max="65535" value="0" class="inp"></div></div>
        <p class="text-[11px] text-charcoal/50 -mt-2">Beranda menampilkan maksimal {{ \App\Models\Layanan::MAKS_UNGGULAN }} layanan aktif yang ditandai unggulan, diurutkan dari angka urutan terkecil. Label hanya teks lencana dan tidak memengaruhi urutan.</p>
        <div><label class="lbl">Foto Layanan (maks. 2 MB)</label><input name="foto" type="file" accept="image/*" class="text-xs"></div>
        <fieldset class="rounded-xl border border-gold/30 bg-ivory/60 p-4">
    <legend class="px-2 text-xs font-semibold uppercase tracking-wide text-burgundy">Foto Tambahan (Galeri Layanan)</legend>
    <div id="galeri-lama" class="flex flex-wrap gap-3 mb-3"></div>
    <input name="galeri[]" type="file" accept="image/*" multiple class="text-xs">
    <p class="text-[11px] text-charcoal/50 mt-2">Bisa memilih beberapa foto sekaligus. Maksimal {{ \App\Models\Layanan::MAKS_FOTO }} foto per layanan, 2 MB per foto. Foto di atas adalah foto sampul, foto tambahan tampil di halaman detail.</p>
</fieldset>

        <button class="btn btn-p w-full py-3">Simpan</button>
    </form></div></div>
    <form id="hapus-foto" method="POST" class="hidden">
    @csrf
    @method('DELETE')
</form>

@endsection
@push('scripts')
<script>
const f = document.getElementById('f'), base = '{{ url('admin/layanan') }}', store = '{{ route('admin.layanan.store') }}';
const benefitList = document.getElementById('benefit-list'), maksBenefit = {{ \App\Models\Layanan::MAKS_BENEFIT }}, maksPanjang = {{ \App\Models\Layanan::MAKS_PANJANG_BENEFIT }};
// Satu baris benefit = benefit[] + benefit_harga[] + benefit_satuan[] (indeks sejajar). Dibuat lewat DOM (bukan innerHTML) agar teks apa pun aman.
const kategori = document.getElementById('kategori'), hargaJual = document.getElementById('harga');
function addBenefit(b) {
    if (benefitList.children.length >= maksBenefit) return;
    b = b || {};
    const row = document.createElement('div'); row.className = 'flex flex-wrap sm:flex-nowrap gap-2 items-center';
    const inp = document.createElement('input'); inp.name = 'benefit[]'; inp.className = 'inp basis-full sm:basis-0 sm:flex-1 min-w-0'; inp.maxLength = maksPanjang; inp.placeholder = 'Contoh: Dekorasi pelaminan 6 meter'; inp.value = b.nama || '';
    const harga = document.createElement('input'); harga.name = 'benefit_harga[]'; harga.type = 'number'; harga.min = 0; harga.step = 1; harga.className = 'inp flex-1 sm:flex-none min-w-0'; harga.style.maxWidth = '8rem'; harga.placeholder = '0'; harga.value = b.harga || ''; harga.setAttribute('aria-label', 'Harga poin (Rp)');
    const satuan = document.createElement('input'); satuan.type = 'hidden'; satuan.name = 'benefit_satuan[]'; satuan.value = b.satuan || '';
    const label = document.createElement('span'); label.className = 'js-satuan w-14 text-xs text-gold-dark font-medium';
    const del = document.createElement('button'); del.type = 'button'; del.className = 'w-8 text-charcoal/40 hover:text-red-600 text-2xl leading-none'; del.setAttribute('aria-label', 'Hapus benefit'); del.textContent = '×';
    del.onclick = () => { row.remove(); if (!benefitList.children.length) addBenefit(); hitungBenefit(); };
    [inp, harga].forEach(el => el.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); addBenefit(); benefitList.lastElementChild.querySelector('input').focus(); } }));
    row.append(inp, harga, satuan, label, del); benefitList.append(row);
    aturSatuan();
}
// Wedding selalu nominal tetap. Catering per porsi, kecuali poin lama yang memang tersimpan sebagai nominal tetap.
function aturSatuan() {
    benefitList.querySelectorAll('[name="benefit_satuan[]"]').forEach(s => {
        if (!s.dataset.asal) s.dataset.asal = s.value || 'per_porsi';
        s.value = kategori.value === 'Wedding' ? 'tetap' : s.dataset.asal;
        s.nextElementSibling.textContent = s.value === 'per_porsi' ? '/porsi' : 'tetap';
    });
}
// Aturan server: total harga poin harus lebih kecil dari harga layanan.
function hitungBenefit() {
    const total = [...benefitList.querySelectorAll('[name="benefit_harga[]"]')].reduce((n, el) => n + (Number(el.value) || 0), 0);
    const lebih = total > 0 && total >= (Number(hargaJual.value) || 0), info = document.getElementById('benefit-total');
    info.textContent = total ? 'Total harga poin: Rp ' + total.toLocaleString('id-ID') + (lebih ? ' (harus lebih kecil dari harga jual)' : '') : '';
    info.className = 'text-xs font-medium mt-2 ' + (lebih ? 'text-red-600' : 'text-burgundy');
}
// Poin Wedding tersimpan 'tetap'; saat kategori diganti ke Catering, poin itu kembali ke bawaan per porsi.
kategori.addEventListener('change', aturSatuan);
benefitList.addEventListener('input', hitungBenefit);
hargaJual.addEventListener('input', hitungBenefit);
document.getElementById('benefit-add').onclick = () => { addBenefit(); benefitList.lastElementChild.querySelector('input').focus(); };
function hapusFoto(id) {
    if (!confirm('Hapus foto ini?')) return;
    const h = document.getElementById('hapus-foto');
    h.action = base + '/foto/' + id;
    h.submit();
}

// lama = isian yang gagal validasi, agar admin tidak perlu mengetik ulang.
function open_(l, lama) {
    f.reset(); document.getElementById('mt').textContent = l ? 'Ubah Layanan' : 'Tambah Layanan';
    f.action = l ? base + '/' + l.id : store; document.getElementById('spoof').innerHTML = l ? '<input type="hidden" name="_method" value="PUT">' : '';
    ['nama', 'kategori', 'satuan', 'harga', 'harga_normal', 'deskripsi', 'label', 'catatan_harga'].forEach(k => document.getElementById(k).value = l ? (l[k] ?? '') : '');
    document.getElementById('tipe_harga').value = (l && l.tipe_harga) ? l.tipe_harga : 'tetap';
    document.getElementById('form_id').value = l ? l.id : '';
    let poin = (l && l.benefit) || [];
    if (lama) {
        ['nama', 'kategori', 'satuan', 'harga', 'harga_normal', 'deskripsi', 'label', 'catatan_harga', 'tipe_harga'].forEach(k => document.getElementById(k).value = lama[k] ?? '');
        poin = (lama.benefit || []).map((nama, i) => ({ nama, harga: (lama.benefit_harga || [])[i], satuan: (lama.benefit_satuan || [])[i] }));
    }
    // Poin Wedding tidak membawa satuan asal, sehingga ganti ke Catering memakai bawaan per porsi.
    if (kategori.value === 'Wedding') poin = poin.map(b => ({ ...b, satuan: '' }));
    benefitList.innerHTML = '';
    poin.forEach(b => addBenefit(b));
    if (!benefitList.children.length) addBenefit();
    hitungBenefit();
    document.getElementById('unggulan').checked = !!(l && l.unggulan);
    document.getElementById('urutan').value = l ? (l.urutan ?? 0) : 0;
    if (lama) {
        document.getElementById('urutan').value = lama.urutan ?? 0;
        document.getElementById('unggulan').checked = !!lama.unggulan;
    }
    const galeriLama = document.getElementById('galeri-lama'); galeriLama.innerHTML = '';
((l && l.galeri) || []).forEach(g => {
    const w = document.createElement('div'); w.className = 'relative';
    const im = document.createElement('img'); im.src = g.url; im.className = 'w-20 h-20 rounded-lg object-cover border border-gold/30';
    const x = document.createElement('button'); x.type = 'button'; x.textContent = '×'; x.setAttribute('aria-label', 'Hapus foto');
    x.className = 'absolute -top-2 -right-2 w-6 h-6 rounded-full bg-red-600 text-white text-sm leading-none';
    x.onclick = () => hapusFoto(g.id);
    w.append(im, x); galeriLama.append(w);
});
    openModal('m');
}
document.getElementById('add').onclick = () => open_(null);
document.querySelectorAll('.js-edit').forEach(b => b.onclick = () => open_(JSON.parse(b.dataset.l)));
@if ($errors->any() && array_key_exists('form_id', session()->getOldInput()))
{
    const lama = @json(session()->getOldInput());
    const tombol = [...document.querySelectorAll('.js-edit')].find(b => String(JSON.parse(b.dataset.l).id) === String(lama.form_id));
    open_(tombol ? JSON.parse(tombol.dataset.l) : null, lama);
}
@endif
</script>
@endpush
