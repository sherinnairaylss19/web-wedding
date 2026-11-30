{{-- Checklist kesiapan acara (tahap 5F-2, sisi admin): progres, daftar tahapan, dan semua aksi kelola.
     Dipakai oleh admin/pemesanan/show.blade.php; membutuhkan $p (pesanan, milestone sudah dimuat) dan $kesiapan
     (MilestonePesananService::ringkasan). Aksi diproses Admin\MilestonePesananController dan kembali ke #checklist-kesiapan.

     Semua teks dicetak dengan {{ }} (ter-escape penuh). Lebar bar hanya berasal dari bilangan bulat 0-100 buatan server.
     Nama field berawalan "tahap" agar tidak bentrok dengan field lain di halaman ini (mis. 'catatan' milik form pembayaran);
     galat 'catatan_tahap' hanya ditampilkan pada baris yang dikirim (penanda tersembunyi _tahap, dibaca lewat old()). --}}
@php
    $beku = $p->status_pemesanan === 'Dibatalkan';   // pesanan batal: checklist dibekukan (controller menolak semua perubahan)
    $daftarTahap = $p->milestone->values();
    $jumlahTahap = $daftarTahap->count();
    $maksTahap = \App\Http\Controllers\Admin\MilestonePesananController::MAKS_TAHAPAN;
    $warnaStatus = ['Selesai' => 'b-green', 'Berjalan' => 'b-blue', 'Menunggu' => 'b-gray', 'Dihentikan' => 'b-red'];
    $galatTambah = $errors->hasAny(['judul_tahap', 'catatan_tahap_baru', 'urutan_tahap']);
@endphp
<div id="checklist-kesiapan" class="card overflow-hidden scroll-mt-28">
    <div class="px-6 py-4 border-b border-gold/20">
        <h2 class="font-serif text-lg text-burgundy">Checklist Kesiapan Acara</h2>
        <p class="text-xs text-charcoal/60 mt-1">Tahapan persiapan acara yang dilihat pelanggan di halaman status pesanannya. Catatan tahapan ikut tampil ke pelanggan.</p>
    </div>

    @if ($errors->has('milestone'))
        <div role="alert" class="mx-6 mt-6 rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3">
            <p class="font-semibold">Checklist tidak dapat diubah</p>
            <p class="mt-0.5">{{ $errors->first('milestone') }}</p>
        </div>
    @endif

    @if ($beku)
        <p class="mx-6 mt-6 rounded-xl bg-ivory border border-gold/30 text-xs text-charcoal/70 px-4 py-3">Pesanan ini dibatalkan, jadi checklist-nya dibekukan: tahapan yang belum selesai tampil “Dihentikan” bagi pelanggan. Ubah status pemesanan lebih dulu bila perlu koreksi.</p>
    @endif

    @if ($kesiapan['ada'])
        <div class="p-6 pb-2">
            <div class="flex items-end justify-between gap-4">
                <p class="text-xs uppercase tracking-wider text-charcoal/50">{{ $kesiapan['selesai'] }} dari {{ $kesiapan['total'] }} tahapan selesai</p>
                <p class="font-serif text-3xl leading-none text-burgundy">{{ $kesiapan['persen'] }}%</p>
            </div>
            <div class="mt-3 h-3 rounded-full bg-ivory border border-gold/40 overflow-hidden" role="progressbar" aria-label="Persentase kesiapan acara" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $kesiapan['persen'] }}">
                <div class="h-full rounded-full" style="width: {{ (int) $kesiapan['persen'] }}%; background: linear-gradient(90deg, #4A0E17, #800020 55%, #D4AF37);"></div>
            </div>
        </div>

        <ol class="mt-4 divide-y divide-gray-100 border-t border-gray-100">
            @foreach ($daftarTahap as $m)
                @php
                    $t = $kesiapan['tahap'][$loop->index] ?? null;   // ringkasan() memakai urutan yang sama dengan $p->milestone
                    $status = $t['status'] ?? ($m->selesai ? 'Selesai' : 'Menunggu');
                    $baris = (string) old('_tahap') === (string) $m->id;
                    $galatCatatan = $baris && $errors->has('catatan_tahap');
                @endphp
                <li id="tahap-{{ $m->id }}" class="px-6 py-5 text-sm" @if ($status === 'Berjalan') aria-current="step" @endif>
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="flex min-w-0 flex-1 gap-3">
                            @if ($m->selesai)
                                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-burgundy text-gold text-sm font-semibold" aria-hidden="true">✓</span>
                            @elseif ($status === 'Berjalan')
                                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border-2 border-gold bg-ivory text-burgundy text-sm font-semibold" aria-hidden="true">{{ $loop->iteration }}</span>
                            @else
                                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-gray-300 bg-white text-charcoal/40 text-sm" aria-hidden="true">{{ $loop->iteration }}</span>
                            @endif
                            <div class="min-w-0">
                                <p class="font-medium {{ $m->selesai || $status === 'Berjalan' ? 'text-burgundy' : 'text-charcoal/70' }}">{{ $m->judul }}
                                    <span class="badge {{ $warnaStatus[$status] ?? 'b-gray' }} align-middle ml-1">{{ $status }}</span></p>
                                @if ($m->selesai && $m->selesai_pada)
                                    <p class="mt-0.5 text-xs text-charcoal/60">Selesai pada {{ $m->selesai_pada->copy()->timezone('Asia/Jakarta')->translatedFormat('j M Y, H:i') }} WIB</p>
                                @endif
                                @if (filled($m->catatan))
                                    <p class="mt-1.5 text-xs text-charcoal/70 whitespace-pre-line"><span class="text-charcoal/50">Catatan:</span> {{ $m->catatan }}</p>
                                @endif
                            </div>
                        </div>

                        @unless ($beku)
                            <div class="flex flex-wrap items-center gap-2">
                                <form method="POST" action="{{ route('admin.pemesanan.milestone.selesai', [$p, $m]) }}">@csrf @method('PATCH')
                                    <input type="hidden" name="selesai" value="{{ $m->selesai ? 0 : 1 }}">
                                    <button type="submit" class="btn btn-sm {{ $m->selesai ? 'btn-o' : 'btn-p' }}">{{ $m->selesai ? 'Batalkan selesai' : '✓ Tandai selesai' }}</button>
                                </form>
                                <form method="POST" action="{{ route('admin.pemesanan.milestone.destroy', [$p, $m]) }}" onsubmit="return confirm('Hapus tahapan ini dari checklist?')">@csrf @method('DELETE')
                                    <button type="submit" class="btn btn-o btn-sm !text-red-700 !border-red-300">Hapus</button>
                                </form>
                            </div>
                        @endunless
                    </div>

                    @unless ($beku)
                        <details class="mt-3 ml-11" @if ($galatCatatan) open @endif>
                            <summary class="cursor-pointer text-xs text-gold-dark hover:text-burgundy">{{ filled($m->catatan) ? 'Ubah catatan' : 'Tambah catatan' }}</summary>
                            <form method="POST" action="{{ route('admin.pemesanan.milestone.catatan', [$p, $m]) }}" class="mt-2 space-y-2">@csrf @method('PATCH')
                                <input type="hidden" name="_tahap" value="{{ $m->id }}">
                                <label for="catatan_tahap_{{ $m->id }}" class="lbl">Catatan untuk pelanggan <span class="text-charcoal/40 font-normal">(maks 500 karakter, boleh dikosongkan)</span></label>
                                <textarea id="catatan_tahap_{{ $m->id }}" name="catatan_tahap" rows="2" maxlength="500" class="inp resize-none {{ $galatCatatan ? '!border-red-400' : '' }}" placeholder="Contoh: Dekorasi dipasang H-1 pukul 14.00">{{ $baris ? old('catatan_tahap', $m->catatan) : $m->catatan }}</textarea>
                                @if ($galatCatatan)<p class="text-xs text-red-700">{{ $errors->first('catatan_tahap') }}</p>@endif
                                <button type="submit" class="btn btn-o btn-sm">Simpan catatan</button>
                            </form>
                        </details>
                    @endunless
                </li>
            @endforeach
        </ol>
    @elseif (! $beku)
        <div class="p-6">
            <p class="text-sm text-charcoal/70">Pesanan ini belum memiliki tahapan (misalnya pesanan lama). Buat tahapan bawaan yang sesuai kategori layanan (Wedding, Catering, atau campuran); status pesanan saat ini ikut menentukan tahapan mana yang sudah selesai.</p>
            <form method="POST" action="{{ route('admin.pemesanan.milestone.bawaan', $p) }}" class="mt-4">@csrf
                <button type="submit" class="btn btn-p btn-sm">✨ Buat Tahapan Bawaan</button>
            </form>
            <p class="mt-3 text-[11px] text-charcoal/50">Gunakan tahapan bawaan lebih dulu bila diperlukan: setelah ada satu tahapan (termasuk yang ditambah manual), tahapan bawaan tidak dibuat lagi.</p>
        </div>
    @else
        <p class="p-6 text-sm text-charcoal/50">Pesanan ini tidak memiliki tahapan.</p>
    @endif

    @unless ($beku)
        <details id="tambah-tahap" class="border-t border-gold/20" @if ($galatTambah) open @endif>
            <summary class="px-6 py-4 cursor-pointer font-medium text-burgundy">+ Tambah tahapan baru</summary>
            @if ($jumlahTahap >= $maksTahap)
                <p class="px-6 pb-6 text-xs text-charcoal/60">Satu pesanan maksimal memiliki {{ $maksTahap }} tahapan. Hapus tahapan yang tidak perlu sebelum menambah yang baru.</p>
            @else
                <form method="POST" action="{{ route('admin.pemesanan.milestone.store', $p) }}" class="px-6 pb-6 grid sm:grid-cols-6 gap-3">@csrf
                    <div class="sm:col-span-4">
                        <label for="judul_tahap" class="lbl">Judul tahapan <span class="text-red-600">*</span></label>
                        <input id="judul_tahap" name="judul_tahap" maxlength="150" value="{{ old('judul_tahap') }}" class="inp {{ $errors->has('judul_tahap') ? '!border-red-400' : '' }}" placeholder="Contoh: Fitting busana pengantin" required>
                        @error('judul_tahap')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <div class="sm:col-span-2">
                        <label for="urutan_tahap" class="lbl">Posisi <span class="text-charcoal/40 font-normal">(opsional)</span></label>
                        <input id="urutan_tahap" name="urutan_tahap" type="number" min="1" value="{{ old('urutan_tahap') }}" class="inp {{ $errors->has('urutan_tahap') ? '!border-red-400' : '' }}" placeholder="Paling akhir">
                        @error('urutan_tahap')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                        <p class="mt-1 text-[11px] text-charcoal/50">1 s/d {{ $jumlahTahap + 1 }}. Kosong = di akhir.</p>
                    </div>
                    <div class="sm:col-span-6">
                        <label for="catatan_tahap_baru" class="lbl">Catatan <span class="text-charcoal/40 font-normal">(opsional, maks 500 karakter)</span></label>
                        <textarea id="catatan_tahap_baru" name="catatan_tahap_baru" rows="2" maxlength="500" class="inp resize-none {{ $errors->has('catatan_tahap_baru') ? '!border-red-400' : '' }}">{{ old('catatan_tahap_baru') }}</textarea>
                        @error('catatan_tahap_baru')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <div class="sm:col-span-6"><button type="submit" class="btn btn-p btn-sm">Tambah Tahapan</button></div>
                </form>
            @endif
        </details>
    @endunless
</div>
