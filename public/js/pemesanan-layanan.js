
/*
 * Form pemesanan: baris layanan, benefit yang bisa diubah klien, dan pratinjau harga dari POST /pemesanan/kalkulasi.
 * Harga tidak pernah dihitung di browser; semua angka berasal dari server (KalkulasiHargaService).
 */
(() => {
    const cfg = window.IKES_PEMESANAN;
    const rowsEl = document.getElementById('rows'), tpl = document.getElementById('tplRow'), addBtn = document.getElementById('addRow');
    const panel = document.getElementById('panel'), alertEl = document.getElementById('errLayanan'), form = rowsEl.closest('form');
    const MAKS = parseInt(rowsEl.dataset.maks, 10) || 50;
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

    const weddingDiBarisLain = r => baris().some(x => x !== r && kategori(x) === 'Wedding');

    // Alasan layanan tidak boleh dipilih di baris r ('' = boleh). Pilihan aktif baris itu sendiri selalu boleh.
    function alasanTerkunci(r, id, kat) {
        if (!id || id === idLayanan(r)) return '';
        if (baris().some(x => x !== r && idLayanan(x) === id)) return 'Sudah dipilih';
        return kat === 'Wedding' && weddingDiBarisLain(r) ? 'Kategori Wedding sudah dipilih' : '';
    }

    // Nonaktifkan layanan yang sudah dipilih di baris lain, dan paket Wedding lain bila sudah ada satu.
    function perbaruiPilihanLayanan() {
        baris().forEach(r => {
            Array.from(q(r, '[data-layanan]').options).forEach(option => {
                option.disabled = !!alasanTerkunci(r, option.value, option.dataset.kategori);
            });
            q(r, '[data-info-wedding]').hidden = kategori(r) === 'Wedding' || !weddingDiBarisLain(r);
        });
    }

    // Masih ada layanan untuk baris baru? Tidak dihitung: yang sudah dipilih, Wedding lain, dan jatah baris yang masih kosong.
    function bisaTambahBaris() {
        const semua = baris();
        if (!semua.length || semua.length >= MAKS) return false;
        const terpakai = new Set(semua.map(idLayanan)), adaWedding = semua.some(r => kategori(r) === 'Wedding');
        const sisa = Array.from(q(semua[0], '[data-layanan]').options)
            .filter(o => o.value && !terpakai.has(o.value) && !(adaWedding && o.dataset.kategori === 'Wedding'));
        return sisa.length > semua.filter(r => !idLayanan(r)).length;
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

    const kunci = s => (rapikan([s])[0] || '').toLowerCase();
    const addonUntuk = r => (cfg.addon || []).filter(a => !a.kategori || a.kategori === kategori(r));
    const bawaan = r => new Set((cfg.katalog[idLayanan(r)] || []).map(kunci));
    const labelHarga = a => '+ ' + rp(a.harga) + (a.satuan === 'per_porsi' ? ' per porsi/box' : ' (sekali)');

    // Sama dengan urutan pencocokan di server: benefit bawaan dulu, lalu item tambahan; selain itu di luar katalog.
    function cocokkan(r, teks) {
        const k = kunci(teks);
        if (!k) return { tipe: 'kosong' };
        if (bawaan(r).has(k)) return { tipe: 'bawaan' };
        const a = addonUntuk(r).find(x => kunci(x.nama) === k);
        return a ? { tipe: 'addon', item: a } : { tipe: 'custom' };
    }

    // Keterangan di bawah poin. Hanya informasi; harga dan penanda "perlu penawaran" tetap ditentukan server.
    function tandai(r, li) {
        const input = q(li, '[data-poin]'), ket = q(li, '[data-ket]'), c = cocokkan(r, input.value);
        const manual = c.tipe === 'custom' || (c.tipe === 'kosong' && input.hasAttribute('data-manual'));
        ket.textContent = c.tipe === 'addon' ? 'Item tambahan · ' + labelHarga(c.item) : manual ? 'Di luar katalog · perlu penawaran harga' : '';
        ket.className = 'text-[11px] mt-1 ' + (manual ? 'text-amber-700' : 'text-gold-dark');
        ket.hidden = !ket.textContent;
    }

    function barisBenefit(r, teks, manual) {
        const li = el('li'), atas = el('div', 'flex items-center gap-2'), ket = el('p');
        ket.setAttribute('data-ket', '');
        const input = el('input', 'inp flex-1 min-w-0 text-sm');
        input.type = 'text';
        input.name = 'items[' + r.dataset.index + '][custom_benefits][]';
        input.maxLength = cfg.maksPanjang;
        input.value = teks;
        input.placeholder = manual ? 'Tulis permintaan Anda (maks. ' + cfg.maksPanjang + ' karakter)' : 'Tulis benefit';
        input.setAttribute('aria-label', 'Benefit layanan');
        if (manual) input.setAttribute('data-manual', '');
        // Item dari katalog dikunci: mengubah namanya akan membuatnya dianggap di luar katalog. Hapus lalu pilih ulang.
        else input.readOnly = cocokkan(r, teks).tipe === 'addon';
        input.setAttribute('data-poin', '');
        const hapus = el('button', 'shrink-0 text-charcoal/40 hover:text-red-600 text-2xl leading-none px-2', '×');
        hapus.type = 'button';
        hapus.setAttribute('aria-label', 'Hapus benefit');
        hapus.setAttribute('data-hapus-benefit', '');
        atas.append(input, hapus);
        li.append(atas, ket);
        tandai(r, li);
        return li;
    }

    function statusBenefit(r) {
        const n = r.querySelectorAll('[data-poin]').length;
        q(r, '[data-benefit-jumlah]').textContent = n + '/' + cfg.maksBenefit + ' poin';
        q(r, '[data-benefit-kosong]').hidden = n > 0;
        q(r, '[data-tambah-benefit]').disabled = n >= cfg.maksBenefit;
        if (n >= cfg.maksBenefit) tutupPilihan(r);
        isiDihapus(r);
    }

    // Benefit bawaan paket yang sudah dihapus (atau diubah namanya) klien, masing-masing dengan tombol "Kembalikan".
    function isiDihapus(r) {
        const poin = Array.from(r.querySelectorAll('[data-poin]'), i => kunci(i.value)), ada = new Set(poin);
        const hilang = (cfg.katalog[idLayanan(r)] || []).filter(t => !ada.has(kunci(t)));
        q(r, '[data-dihapus-daftar]').replaceChildren(...hilang.map(t => {
            const li = el('li', 'flex items-center justify-between gap-3');
            const b = el('button', 'shrink-0 text-xs font-medium text-burgundy hover:text-gold-dark underline transition disabled:opacity-40 disabled:cursor-not-allowed', 'Kembalikan');
            b.type = 'button';
            b.disabled = poin.length >= cfg.maksBenefit;
            b.setAttribute('data-kembalikan', t);
            b.setAttribute('aria-label', 'Kembalikan benefit ' + t);
            li.append(el('span', 'text-xs text-charcoal/50 line-through min-w-0 break-words', t), b);
            return li;
        }));
        q(r, '[data-dihapus]').hidden = !hilang.length;
    }

    // Disisipkan kembali sesuai urutan benefit paket.
    function kembalikan(r, teks) {
        if (r.querySelectorAll('[data-poin]').length >= cfg.maksBenefit) return;
        const urut = (cfg.katalog[idLayanan(r)] || []).map(kunci), posisi = urut.indexOf(kunci(teks));
        const sesudah = Array.from(r.querySelectorAll('[data-poin]')).find(i => urut.indexOf(kunci(i.value)) > posisi);
        const li = barisBenefit(r, teks);
        if (sesudah) sesudah.closest('li').before(li); else q(r, '[data-benefit-daftar]').appendChild(li);
        statusBenefit(r);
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
        tutupPilihan(r);
        q(r, '[data-benefit-daftar]').replaceChildren(...daftar.map(t => barisBenefit(r, t)));
        statusBenefit(r);
    }

    // teks kosong + manual = poin "Lainnya (ketik manual)"; teks = nama item katalog yang dipilih.
    function tambahBenefit(r, teks, setelah) {
        if (r.querySelectorAll('[data-poin]').length >= cfg.maksBenefit) return;
        const li = barisBenefit(r, teks, !teks);
        if (setelah) setelah.after(li); else q(r, '[data-benefit-daftar]').appendChild(li);
        statusBenefit(r);
        if (!teks) li.querySelector('input').focus();
    }

    /* ---------- Pilihan item tambahan ---------- */

    function tutupPilihan(r) {
        q(r, '[data-pilih-benefit]').hidden = true;
        q(r, '[data-tambah-benefit]').setAttribute('aria-expanded', 'false');
    }

    function isiPilihan(r) {
        const cari = kunci(q(r, '[data-cari-item]').value), semua = addonUntuk(r), paket = bawaan(r);
        const terpakai = new Set(Array.from(r.querySelectorAll('[data-poin]'), i => kunci(i.value)));
        const cocok = semua.filter(a => kunci(a.nama).includes(cari));
        q(r, '[data-item-daftar]').replaceChildren(...cocok.map(a => {
            const li = el('li'), b = el('button', 'w-full flex justify-between items-baseline gap-3 px-2 py-2 text-left text-xs rounded-lg hover:bg-white transition disabled:opacity-40 disabled:cursor-not-allowed');
            b.type = 'button';
            b.disabled = terpakai.has(kunci(a.nama));
            b.setAttribute('data-item', a.nama);
            // Nama yang sama dengan benefit bawaan dihitung server sebagai bawaan (tanpa tambahan biaya).
            const info = b.disabled ? 'Sudah dipilih' : paket.has(kunci(a.nama)) ? 'Termasuk paket' : labelHarga(a);
            b.append(el('span', 'text-charcoal min-w-0 break-words', a.nama), el('span', 'shrink-0 font-semibold text-burgundy', info));
            li.appendChild(b);
            return li;
        }));
        const kosong = q(r, '[data-item-kosong]');
        kosong.textContent = semua.length ? 'Tidak ada item yang cocok.' : 'Belum ada item tambahan untuk layanan ini.';
        kosong.hidden = cocok.length > 0;
    }

    function bukaPilihan(r) {
        if (!q(r, '[data-pilih-benefit]').hidden) return tutupPilihan(r);
        baris().forEach(tutupPilihan);
        q(r, '[data-cari-item]').value = '';
        isiPilihan(r);
        q(r, '[data-pilih-benefit]').hidden = false;
        q(r, '[data-tambah-benefit]').setAttribute('aria-expanded', 'true');
        q(r, '[data-cari-item]').focus();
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
        const sidik = JSON.stringify(items);
        if (sidik === kunciTerakhir) return;        // tidak ada yang mengubah harga
        kunciTerakhir = sidik;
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
        addBtn.classList.toggle('hidden', !bisaTambahBaris());
        jadwalkan(jeda);
    }

    rowsEl.addEventListener('change', e => {
        if (!e.target.matches('[data-layanan]')) return;
        const r = e.target.closest('[data-row]'), k = kategori(r);
        if (k) q(r, '[data-jumlah]').value = k === 'Catering' ? 100 : 1;
        sync();
    });
    rowsEl.addEventListener('input', e => {
        if (e.target.matches('[data-poin]')) {
            tandai(e.target.closest('[data-row]'), e.target.closest('li'));
            isiDihapus(e.target.closest('[data-row]'));
        }
        if (e.target.matches('[data-cari-item]')) isiPilihan(e.target.closest('[data-row]'));
        if (e.target.matches('[data-jumlah], [data-poin]')) jadwalkan();
        if (e.target.matches('[data-request]')) hitungHuruf(e.target);
    });
    rowsEl.addEventListener('keydown', e => {
        const r = e.target.closest('[data-row]');
        if (e.key === 'Escape' && e.target.closest('[data-pilih-benefit]')) {
            e.preventDefault();
            tutupPilihan(r);
            return q(r, '[data-tambah-benefit]').focus();
        }
        if (e.key !== 'Enter') return;
        // Enter pada pencarian memilih hasil pertama; Enter tidak boleh mengirim form.
        if (e.target.matches('[data-cari-item]')) {
            e.preventDefault();
            if (e.target.value.trim()) q(r, '[data-item]:not(:disabled)')?.click();
            return;
        }
        // Enter pada kolom benefit menambah poin manual baru.
        if (!e.target.matches('[data-poin]')) return;
        e.preventDefault();
        tambahBenefit(r, '', e.target.closest('li'));
    });
    rowsEl.addEventListener('click', e => {
        const r = e.target.closest('[data-row]');
        if (!r) return;
        const item = e.target.closest('[data-item]');
        if (e.target.closest('[data-tambah-benefit]')) bukaPilihan(r);
        else if (item) {
            tambahBenefit(r, item.dataset.item);
            tutupPilihan(r);
            q(r, '[data-tambah-benefit]').focus();
            jadwalkan();
        } else if (e.target.closest('[data-kembalikan]')) {
            kembalikan(r, e.target.closest('[data-kembalikan]').dataset.kembalikan);
            if (!q(r, '[data-pilih-benefit]').hidden) isiPilihan(r);
            (q(r, '[data-kembalikan]:not(:disabled)') || q(r, '[data-benefit-daftar] [data-poin]')).focus();
            jadwalkan();
        } else if (e.target.closest('[data-item-manual]')) {
            tutupPilihan(r);
            tambahBenefit(r, '');
        } else if (e.target.closest('[data-hapus-benefit]')) {
            e.target.closest('li').remove();
            statusBenefit(r);
            if (!q(r, '[data-pilih-benefit]').hidden) isiPilihan(r);
            q(r, '[data-tambah-benefit]').focus();
            jadwalkan();
        } else if (e.target.closest('[data-hapus-baris]') && baris().length > 1) {
            r.remove();
            sync();
        }
    });
    addBtn.addEventListener('click', () => {
        if (!bisaTambahBaris()) return;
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

    /* ---------- Katalog layanan ("Lihat Semua Layanan & Harga") ---------- */

    const katalog = document.getElementById('dlgKatalog');
    let barisAktif = null, tujuan = null;
    rowsEl.addEventListener('focusin', e => { barisAktif = e.target.closest('[data-row]'); });

    // Baris kosong didahulukan agar pilihan sebelumnya tidak tertimpa; bila semua terisi, baris yang terakhir disentuh.
    function barisTujuan() {
        const semua = baris(), aktif = semua.includes(barisAktif) ? barisAktif : null;
        if (aktif && !idLayanan(aktif)) return aktif;
        return semua.find(r => !idLayanan(r)) || aktif || semua[0];
    }

    function saring(kat) {
        let tampil = 0;
        katalog.querySelectorAll('[data-kartu]').forEach(k => {
            k.hidden = kat !== 'Semua' && k.dataset.kategori !== kat;
            if (!k.hidden) tampil++;
        });
        katalog.querySelectorAll('[data-filter]').forEach(b => {
            const aktif = b.dataset.filter === kat;
            b.classList.toggle('tab-active', aktif);
            b.setAttribute('aria-pressed', String(aktif));
        });
        q(katalog, '[data-katalog-kosong]').hidden = tampil > 0;
    }

    document.getElementById('bukaKatalog').addEventListener('click', () => {
        tujuan = barisTujuan();
        const id = idLayanan(tujuan), nama = id ? q(tujuan, '[data-layanan]').selectedOptions[0].dataset.nama : '';
        q(katalog, '[data-katalog-tujuan]').textContent = 'Pilihan akan mengisi layanan ke-' + (baris().indexOf(tujuan) + 1)
            + (id ? ' (saat ini ' + nama + '). Benefit yang sudah Anda ubah ikut diganti.' : '.');
        katalog.querySelectorAll('[data-pilih-paket]').forEach(b => {
            const paket = b.dataset.pilihPaket, alasan = alasanTerkunci(tujuan, paket, b.closest('[data-kartu]').dataset.kategori);
            b.disabled = !!alasan;
            b.textContent = alasan || (paket === id ? 'Sedang Dipilih ✓' : 'Pilih Paket Ini');
        });
        saring('Semua');
        document.documentElement.classList.add('overflow-hidden');
        katalog.showModal();
        q(katalog, '[data-katalog-isi]').scrollTop = 0;
    });

    katalog.addEventListener('close', () => document.documentElement.classList.remove('overflow-hidden'));
    katalog.addEventListener('click', e => {
        // Klik pada latar gelap (elemen dialog itu sendiri) atau tombol × menutup katalog; Esc ditangani browser.
        if (e.target === katalog || e.target.closest('[data-tutup-katalog]')) return katalog.close();
        const filter = e.target.closest('[data-filter]');
        if (filter) return saring(filter.dataset.filter);
        const pilih = e.target.closest('[data-pilih-paket]');
        if (!pilih || pilih.disabled) return;
        const select = q(tujuan, '[data-layanan]');
        katalog.close();
        // Paket yang sama tidak memicu change, agar jumlah dan benefit yang sudah diisi tidak direset.
        if (select.value !== pilih.dataset.pilihPaket) {
            select.value = pilih.dataset.pilihPaket;
            select.dispatchEvent(new Event('change', { bubbles: true }));   // jumlah, benefit, dan harga dihitung ulang
        }
        select.focus({ preventScroll: true });
        tujuan.scrollIntoView({ block: 'center' });
    });

    sync(0);
})();
