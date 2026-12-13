
/*
 * Form pemesanan: baris layanan, benefit yang bisa diubah klien, dan pratinjau harga dari POST /pemesanan/kalkulasi.
 * Harga tidak pernah dihitung di browser; semua angka berasal dari server (KalkulasiHargaService).
 */
(() => {
    const cfg = window.IKES_PEMESANAN;
    const rowsEl = document.getElementById('rows'), tpl = document.getElementById('tplRow'), addBtn = document.getElementById('addRow');
    const panel = document.getElementById('panel'), alertEl = document.getElementById('errLayanan'), form = rowsEl.closest('form');
    const MAKS = parseInt(rowsEl.dataset.maks, 10) || 2;
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    let next = parseInt(rowsEl.dataset.next, 10) || 0;

    const rp = n => 'Rp ' + Math.round(n).toLocaleString('id-ID');
    const selisih = n => (n > 0 ? '+ ' : '− ') + rp(Math.abs(n));
    const baris = () => Array.from(rowsEl.querySelectorAll('[data-row]'));
    const el = (tag, cls, teks) => { const e = document.createElement(tag); if (cls) e.className = cls; if (teks !== undefined) e.textContent = teks; return e; };
    const q = (r, s) => r.querySelector(s);
    const idLayanan = r => q(r, '[data-layanan]').value;
    const kategori = r => { const s = q(r, '[data-layanan]'); return s.value ? s.selectedOptions[0].dataset.kategori : null; };
    const hitungHuruf = ta => { q(ta.closest('[data-row]'), '[data-hitung]').textContent = ta.value.length; };

    // Nonaktifkan layanan yang sudah dipilih pada baris lainnya.
    function perbaruiPilihanLayanan() {
        const semuaBaris = baris();

        semuaBaris.forEach(r => {
            const select = q(r, '[data-layanan]');
            const dipakai = new Set(
                semuaBaris
                    .filter(x => x !== r)
                    .map(idLayanan)
                    .filter(Boolean)
            );

            Array.from(select.options).forEach(option => {
                if (!option.value) return;

                // Pilihan aktif pada baris sendiri tetap bisa dipertahankan.
                option.disabled = dipakai.has(option.value) && option.value !== select.value;
            });
        });
    }

    // Sama dengan Layanan::bersihkanBenefit di server: rapikan spasi, buang yang kosong dan duplikat.
    function rapikan(daftar) {
        const hasil = new Map();
        daftar.forEach(t => {
            const s = t.replace(/\s+/g, ' ').trim(), k = s.toLowerCase();
            if (s && !hasil.has(k)) hasil.set(k, s);
        });
        return Array.from(hasil.values());
    }

    /* ---------- Kotak Benefit Layanan ---------- */

    function barisBenefit(r, teks) {
        const li = el('li', 'flex items-center gap-2');
        const input = el('input', 'inp flex-1 min-w-0 text-sm');
        input.type = 'text';
        input.name = 'items[' + r.dataset.index + '][custom_benefits][]';
        input.maxLength = cfg.maksPanjang;
        input.value = teks;
        input.placeholder = 'Tulis benefit';
        input.setAttribute('aria-label', 'Benefit layanan');
        input.setAttribute('data-poin', '');
        const hapus = el('button', 'shrink-0 text-charcoal/40 hover:text-red-600 text-2xl leading-none px-2', '×');
        hapus.type = 'button';
        hapus.setAttribute('aria-label', 'Hapus benefit');
        hapus.setAttribute('data-hapus-benefit', '');
        li.append(input, hapus);
        return li;
    }

    function statusBenefit(r) {
        const n = r.querySelectorAll('[data-poin]').length;
        q(r, '[data-benefit-jumlah]').textContent = n + '/' + cfg.maksBenefit + ' poin';
        q(r, '[data-benefit-kosong]').hidden = n > 0;
        q(r, '[data-tambah-benefit]').disabled = n >= cfg.maksBenefit;
    }

    // Isi ulang hanya bila layanan baris ini berganti, agar suntingan klien tidak tertimpa.
    function isiBenefit(r) {
        const id = idLayanan(r);
        if (r.dataset.untuk === id) return;
        const pertama = r.dataset.untuk === undefined;
        r.dataset.untuk = id;
        q(r, '[data-benefit]').hidden = !id;
        q(r, '[data-penanda]').disabled = !id;
        if (!pertama) q(r, '[data-benefit-error]').textContent = '';
        // data-lama = isian sebelum validasi server gagal; dipakai sekali saat halaman dimuat.
        const daftar = !id ? [] : (r.dataset.lama !== undefined ? JSON.parse(r.dataset.lama) : (cfg.katalog[id] || []));
        delete r.dataset.lama;
        q(r, '[data-benefit-daftar]').replaceChildren(...daftar.map(t => barisBenefit(r, t)));
        statusBenefit(r);
    }

    function tambahBenefit(r, setelah) {
        if (r.querySelectorAll('[data-poin]').length >= cfg.maksBenefit) return;
        const li = barisBenefit(r, '');
        if (setelah) setelah.after(li); else q(r, '[data-benefit-daftar]').appendChild(li);
        statusBenefit(r);
        li.querySelector('input').focus();
    }

    /* ---------- Pratinjau harga ---------- */

    let timer = null, ctrl = null, kunciTerakhir = null, nomor = 0;

    function muatan() {
        const rows = baris().filter(r => idLayanan(r));
        const items = rows.map(r => ({
            layanan_id: Number(idLayanan(r)),
            jumlah: q(r, '[data-jumlah]').value,
            custom_benefits: rapikan(Array.from(r.querySelectorAll('[data-poin]'), i => i.value)),
        }));
        return { rows, items };
    }

    function pesanPanel(teks) {
        panel.replaceChildren(el('p', 'text-sm text-charcoal/60', teks));
    }

    function rincianTeks(r, teks, cls) {
        const box = q(r, '[data-rincian]');
        box.replaceChildren(el('p', 'text-xs ' + cls, teks));
        box.hidden = false;
    }

    function setGalatUmum(teks) {
        alertEl.textContent = teks;
        alertEl.hidden = !teks;
    }

    function jadwalkan(jeda = 400) {
        const { rows, items } = muatan();
        baris().forEach(r => { if (!idLayanan(r)) q(r, '[data-rincian]').hidden = true; });
        const kunci = JSON.stringify(items);
        if (kunci === kunciTerakhir) return;
        kunciTerakhir = kunci;
        const no = ++nomor;
        clearTimeout(timer);
        if (ctrl) ctrl.abort();
        panel.removeAttribute('aria-busy');
        if (!items.length) {
            setGalatUmum('');
            pesanPanel('Belum ada layanan dipilih. Pilih layanan pada formulir untuk melihat estimasi biaya.');
            return;
        }
        panel.setAttribute('aria-busy', 'true');
        pesanPanel('Menghitung harga…');
        rows.forEach(r => rincianTeks(r, 'Menghitung harga…', 'text-charcoal/50'));
        timer = setTimeout(() => kirim(rows, items, no), jeda);
    }

    async function kirim(rows, items, no) {
        ctrl = new AbortController();
        let res = null, data = null;
        try {
            res = await fetch(cfg.url, {
                method: 'POST',
                credentials: 'same-origin',
                signal: ctrl.signal,
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ items }),
            });
            data = await res.json().catch(() => null);
        } catch (e) { /* ditangani di bawah */ }
        if (no !== nomor) return;
        panel.removeAttribute('aria-busy');
        if (res && res.ok && data) return tampilkan(rows, data);
        if (res && res.status === 422 && data && data.errors) return tampilkanGalat(rows, data.errors);
        const status = res ? res.status : 0;
        gagal(rows,
            status === 401 || status === 419 ? 'Sesi Anda berakhir. Muat ulang halaman lalu login kembali.'
            : status === 429 ? 'Terlalu banyak perhitungan dalam waktu singkat. Tunggu sebentar, lalu coba lagi.'
            : status === 0 ? 'Tidak dapat menghubungi server. Periksa koneksi Anda.'
            : 'Harga belum dapat dihitung. Silakan coba lagi.');
    }

    function tampilkan(rows, data) {
        setGalatUmum('');
        const perId = new Map(data.items.map(i => [String(i.layanan_id), i]));
        rows.forEach(r => {
            const item = perId.get(idLayanan(r));
            if (!item) return;
            q(r, '[data-benefit-error]').textContent = '';
            const box = q(r, '[data-rincian]'), dl = el('dl', 'space-y-1 text-xs text-charcoal/70');
            const pasangan = (label, nilai, cls) => {
                const d = el('div', 'flex justify-between gap-3');
                d.append(el('dt', '', label), el('dd', cls || 'whitespace-nowrap', nilai));
                dl.appendChild(d);
            };
            const satuan = item.rincian_harga.satuan;
            pasangan('Harga satuan', rp(item.harga_satuan) + (satuan ? ' ' + satuan : ''));
            pasangan(kategori(r) === 'Wedding' ? 'Jumlah paket' : 'Jumlah porsi/box', item.jumlah.toLocaleString('id-ID'));
            if (item.penyesuaian) pasangan('Penyesuaian benefit', selisih(item.penyesuaian));
            pasangan('Subtotal', rp(item.subtotal), 'whitespace-nowrap font-semibold text-burgundy');
            box.replaceChildren(dl);
            if (item.rincian_harga.perlu_penawaran) {
                box.appendChild(el('p', 'mt-2 inline-block rounded-full bg-amber-50 border border-amber-300 text-amber-800 text-[11px] font-semibold px-3 py-1', 'Perlu penawaran'));
            }
            box.hidden = false;
        });

        const ul = el('ul', 'space-y-4 text-sm');
        data.items.forEach(i => {
            const li = el('li', 'flex justify-between gap-3'), kiri = el('div');
            const satuan = i.rincian_harga.satuan;
            kiri.append(el('p', 'font-medium text-burgundy', i.nama), el('p', 'text-xs text-charcoal/60', i.jumlah.toLocaleString('id-ID') + ' × ' + rp(i.harga_satuan) + (satuan ? ' ' + satuan : '')));
            if (i.penyesuaian) kiri.appendChild(el('p', 'text-xs text-charcoal/60', 'Benefit: ' + selisih(i.penyesuaian)));
            if (i.rincian_harga.perlu_penawaran) kiri.appendChild(el('p', 'text-[11px] font-semibold text-amber-700', 'Perlu penawaran'));
            li.append(kiri, el('span', 'whitespace-nowrap', rp(i.subtotal)));
            ul.appendChild(li);
        });
        const foot = el('div', 'mt-5 pt-4 border-t border-gold/30 flex justify-between items-baseline gap-3');
        foot.append(el('span', 'font-medium text-burgundy text-sm', 'Estimasi Total'), el('span', 'font-serif text-xl text-burgundy whitespace-nowrap', rp(data.total)));
        panel.replaceChildren(ul, foot);
        if (data.perlu_penawaran) {
            panel.appendChild(el('p', 'mt-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs px-3 py-2', 'Ada item di luar katalog, jadi perlu penawaran. Angka di atas belum termasuk item tersebut; harga akhir dikonfirmasi admin.'));
        }
    }

    // errors = { "items": [...], "items.0.custom_benefits": [...] }; indeksnya mengikuti urutan baris yang dikirim.
    function tampilkanGalat(rows, errors) {
        const umum = [], perBaris = new Map();
        rows.forEach(r => { q(r, '[data-benefit-error]').textContent = ''; q(r, '[data-rincian]').hidden = true; });
        Object.entries(errors).forEach(([kunci, pesan]) => {
            const m = kunci.match(/^items\.(\d+)\.(\w+)/), r = m && rows[m[1]];
            if (!r) umum.push(...pesan);
            else if (m[2] === 'custom_benefits') q(r, '[data-benefit-error]').textContent = pesan.join(' ');
            else perBaris.set(r, (perBaris.get(r) || []).concat(pesan));
        });
        setGalatUmum(umum.join(' '));
        if (umum.length) {
            rows.filter(r => rows.filter(x => idLayanan(x) === idLayanan(r)).length > 1)
                .forEach(r => perBaris.set(r, (perBaris.get(r) || []).concat(umum)));
        }
        perBaris.forEach((pesan, r) => rincianTeks(r, pesan.join(' '), 'text-red-600'));
        pesanPanel('Total belum dapat dihitung. Perbaiki isian yang ditandai pada formulir.');
    }

    function gagal(rows, teks) {
        rows.forEach(r => rincianTeks(r, 'Harga belum dapat dihitung.', 'text-red-600'));
        const ulang = el('button', 'mt-3 text-sm font-medium text-burgundy underline', 'Coba lagi');
        ulang.type = 'button';
        ulang.addEventListener('click', () => { kunciTerakhir = null; jadwalkan(0); });
        panel.replaceChildren(el('p', 'text-sm text-red-600', teks), ulang);
    }

    /* ---------- Baris layanan ---------- */

    function sync(jeda) {
        // Perbarui pilihan agar layanan yang dipakai baris lain tidak bisa dipilih.
        perbaruiPilihanLayanan();

        baris().forEach(r => {
            const j = q(r, '[data-jumlah]');
            j.readOnly = kategori(r) === 'Wedding';
            if (j.readOnly) j.value = 1;
            hitungHuruf(q(r, '[data-request]'));
            isiBenefit(r);
        });
        const n = baris().length;
        rowsEl.querySelectorAll('[data-hapus-baris]').forEach(b => b.classList.toggle('invisible', n <= 1));
        addBtn.classList.toggle('hidden', n >= MAKS);
        jadwalkan(jeda);
    }

    rowsEl.addEventListener('change', e => {
        if (!e.target.matches('[data-layanan]')) return;
        const r = e.target.closest('[data-row]'), k = kategori(r);
        if (k) q(r, '[data-jumlah]').value = k === 'Catering' ? 100 : 1;
        sync();
    });
    rowsEl.addEventListener('input', e => {
        if (e.target.matches('[data-jumlah], [data-poin]')) jadwalkan();
        if (e.target.matches('[data-request]')) hitungHuruf(e.target);
    });
    rowsEl.addEventListener('keydown', e => {
        if (e.key !== 'Enter' || !e.target.matches('[data-poin]')) return;
        e.preventDefault();
        tambahBenefit(e.target.closest('[data-row]'), e.target.closest('li'));
    });
    rowsEl.addEventListener('click', e => {
        const r = e.target.closest('[data-row]');
        if (!r) return;
        if (e.target.closest('[data-tambah-benefit]')) tambahBenefit(r);
        else if (e.target.closest('[data-hapus-benefit]')) {
            e.target.closest('li').remove();
            statusBenefit(r);
            q(r, '[data-tambah-benefit]').focus();
            jadwalkan();
        } else if (e.target.closest('[data-hapus-baris]') && baris().length > 1) {
            r.remove();
            sync();
        }
    });
    addBtn.addEventListener('click', () => {
        if (baris().length >= MAKS) return;
        rowsEl.insertAdjacentHTML('beforeend', tpl.innerHTML.replaceAll('__I__', String(next++)));
        sync();
    });

    // Saat dikirim: baris benefit kosong dan duplikat tidak ikut.
    form.addEventListener('submit', () => {
        baris().forEach(r => {
            const ada = new Set();
            r.querySelectorAll('[data-poin]').forEach(i => {
                const k = (rapikan([i.value])[0] || '').toLowerCase();
                if (!k || ada.has(k)) i.disabled = true; else ada.add(k);
            });
        });
    });
    // Kembali lewat tombol Back: aktifkan lagi kolom yang dinonaktifkan saat submit.
    window.addEventListener('pageshow', () => rowsEl.querySelectorAll('[data-poin]:disabled').forEach(i => { i.disabled = false; }));

    sync(0);
})();
