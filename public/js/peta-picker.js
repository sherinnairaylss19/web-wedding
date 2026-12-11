/*
 * Pemilih titik lokasi di form pemesanan (Leaflet + OpenStreetMap, tanpa API key).
 *
 * Prinsip: form SELALU bisa diisi tanpa peta. Kolom alamat, lokasi, dan koordinat (lat/lng) adalah input biasa yang ikut
 * terkirim; skrip ini hanya membantu mengisinya. Bila Leaflet gagal dimuat, gambar peta gagal, atau pencarian alamat
 * tidak tersedia, pengguna cukup mengetik manual dan tidak ada yang rusak.
 *
 * Markup: resources/views/client/_peta-picker.blade.php (atribut data-peta, data-lat, data-lng, dst).
 * Tombol "Salin titik dari Alamat Client" (data-salin-dari pada peta Lokasi Acara) menyalin koordinat, dan teks alamat bila
 * kolom lokasi masih kosong, dari peta sumber; tanpa jaringan, jadi tetap berfungsi walau Leaflet gagal dimuat.
 * Konfigurasi: window.IKES_PETA = { cariUrl, alamatUrl, geocoder, pusat: { lat, lng, zoom } } (diisi form pemesanan).
 * Pencarian dan pencarian-alamat-dari-titik dilayani server (PetaController -> GeocodingService -> Nominatim). Bila server
 * tidak bisa menghubungi Nominatim (mis. timeout di komputer lokal), browser memanggil CFG.langsungUrl sebagai cadangan,
 * tetap maksimal 1 permintaan per detik dan hanya atas aksi pengguna (tanpa autocomplete). Semua teks hasil dipasang lewat textContent.
 *
 * Tampilan: peta satelit dengan label (Esri) sebagai bawaan, bisa diganti ke peta biasa (OpenStreetMap). Setelah titik dipilih,
 * panel "Alamat titik terpilih" menampilkan alamat lengkap dan koordinat. Kotak pencarian juga menerima koordinat atau tautan
 * panjang Google Maps, dan singkatan lokal (lihat SINGKATAN) diperluas sebelum dicari. Tombol "Gunakan lokasi saya" memakai GPS.
 */
(function () {
    'use strict';

    var CFG = window.IKES_PETA || {};
    var LEAFLET = {
        css: 'https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css',
        cssSri: 'sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=',
        js: 'https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js',
        jsSri: 'sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=',
    };

    /** Muat Leaflet sekali untuk semua peta di halaman. Ditolak bila CSS/JS gagal atau terlalu lama. */
    function muatLeaflet() {
        if (window.L && window.L.map) return Promise.resolve(window.L);
        if (window.__ikesLeaflet) return window.__ikesLeaflet;

        function muat(el) {
            return new Promise(function (ok, gagal) {
                el.onload = ok;
                el.onerror = function () { gagal(new Error('gagal memuat ' + (el.href || el.src))); };
                document.head.appendChild(el);
            });
        }

        var css = document.createElement('link');
        css.rel = 'stylesheet'; css.href = LEAFLET.css; css.integrity = LEAFLET.cssSri; css.crossOrigin = '';
        var js = document.createElement('script');
        js.src = LEAFLET.js; js.integrity = LEAFLET.jsSri; js.crossOrigin = ''; js.async = true;

        var batas = new Promise(function (_, gagal) { setTimeout(function () { gagal(new Error('terlalu lama')); }, 12000); });
        window.__ikesLeaflet = Promise.race([Promise.all([muat(css), muat(js)]), batas]).then(function () {
            if (!window.L || !window.L.map) throw new Error('Leaflet tidak tersedia');
            return window.L;
        });
        return window.__ikesLeaflet;
    }

    /** Panggil endpoint JSON kita. Melempar Error berisi pesan yang aman ditampilkan ke pengguna. */
    async function ambil(url) {
        var ctl = new AbortController();
        var timer = setTimeout(function () { ctl.abort(); }, 12000);
        try {
            var res = await fetch(url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: ctl.signal,
            });
            // Sesi habis: server mengalihkan ke halaman login (HTML), bukan JSON.
            if (res.redirected) throw new Error('Sesi login Anda berakhir. Muat ulang halaman ini.');

            var data = null;
            try { data = await res.json(); } catch (e) { /* bukan JSON */ }
            if (!res.ok) {
                var galatValidasi = data && data.errors ? Object.values(data.errors)[0] : null;
                var galat = new Error((data && data.pesan) || (galatValidasi && galatValidasi[0]) || 'Pencarian lokasi sedang tidak tersedia.');
                galat.cadangan = res.status >= 500;
                throw galat;
            }
            return data || {};
        } catch (e) {
            if (e.name === 'AbortError' || e instanceof TypeError) {
                var putus = new Error(e.name === 'AbortError' ? 'Pencarian terlalu lama.' : 'Tidak dapat terhubung ke layanan pencarian.');
                putus.cadangan = true;
                throw putus;
            }
            throw e;
        } finally {
            clearTimeout(timer);
        }
    }

    var lewatServer = true;     // menjadi false setelah server gagal menghubungi Nominatim (berlaku sampai halaman dimuat ulang)
    var giliran = 0;

    /** Antrean bersama semua peta: jarak antar permintaan minimal 1,1 detik (kebijakan Nominatim). */
    function jeda() {
        var mulai = Math.max(Date.now(), giliran);
        giliran = mulai + 1100;
        return new Promise(function (ok) { setTimeout(ok, mulai - Date.now()); });
    }

    /** Bentuk satu hasil Nominatim disamakan dengan jawaban server. */
    function rapikan(r) {
        var lat = parseFloat(r && r.lat), lng = parseFloat(r && r.lon);
        if (!isFinite(lat) || !isFinite(lng) || !r.display_name) return null;
        return { label: String(r.display_name).slice(0, 255), nama: String(r.name || '').slice(0, 100), lat: lat, lng: lng };
    }

    async function langsung(path, params) {
        var ctl = new AbortController();
        var timer = setTimeout(function () { ctl.abort(); }, 12000);
        try {
            var qs = new URLSearchParams(Object.assign({ format: 'jsonv2', 'accept-language': 'id' }, params));
            var res = await fetch(CFG.langsungUrl + path + '?' + qs, { signal: ctl.signal, referrerPolicy: 'strict-origin-when-cross-origin' });
            if (!res.ok) throw new Error('status ' + res.status);
            return await res.json();
        } catch (e) {
            throw new Error('Tidak dapat terhubung ke layanan pencarian lokasi. Periksa koneksi internet Anda.');
        } finally {
            clearTimeout(timer);
        }
    }

    /** jenis 'cari' ({q}) -> daftar hasil; jenis 'alamat' ({lat, lng}) -> satu hasil atau null. */
    async function geocode(jenis, p) {
        await jeda();
        if (lewatServer) {
            try {
                var url = jenis === 'cari' ? CFG.cariUrl : CFG.alamatUrl;
                return (await ambil(url + '?' + new URLSearchParams(p))).hasil;
            } catch (e) {
                if (!e.cadangan || !CFG.langsungUrl) throw e;
                lewatServer = false;
                await jeda();
            }
        }
        if (jenis === 'cari') {
            var data = await langsung('/search', { q: p.q, countrycodes: 'id', limit: 5 });
            return (Array.isArray(data) ? data : []).map(rapikan).filter(Boolean);
        }
        return rapikan(await langsung('/reverse', { lat: p.lat, lon: p.lng, zoom: 18 }));
    }

    /**
     * Kata kunci cadangan untuk alamat Indonesia: Nominatim sering tidak menemukan apa pun bila ada RT/RW, nomor rumah, atau
     * awalan "Kel."/"Kec.". Urutan: ketikan asli, versi bersih, lalu wilayah yang lebih luas (kira = titiknya hanya perkiraan).
     */
    function variasiKata(kata) {
        var asli = kata.replace(/\s+/g, ' ').trim();
        var rapi = asli
            .replace(/\brt\b[\s.:]*\d+(\s*[\/-]\s*(rw\b[\s.:]*)?\d+)?/gi, ',')
            .replace(/\brw\b[\s.:]*\d+/gi, ',')
            .replace(/\b(no|nomor)\b[\s.:]*\d+[a-z]?\b/gi, ',')
            .replace(/\bblok\b[\s.]*([a-z]{0,2}[\s-]?\d+[a-z]?|[a-z]\b)/gi, ',')
            .replace(/\b\d{5}\b/g, ',')
            .replace(/\b(jl|jln)\b\.?\s*/gi, 'Jalan ')
            .replace(/\bgg\b\.?\s*/gi, 'Gang ')
            .replace(/\b(desa|ds|kelurahan|kel|kecamatan|kec|kabupaten|kab|provinsi|prov)\b\.?/gi, ',');
        var bagian = rapi.split(',')
            .map(function (s) { return s.replace(/\s+/g, ' ').replace(/^[\s.\/-]+|[\s.\/-]+$/g, ''); })
            .filter(Boolean);
        var daftar = [{ q: asli, kira: false }];
        function tambah(q, kira) {
            q = q.slice(0, 150);
            var ada = daftar.some(function (d) { return d.q.toLowerCase() === q.toLowerCase(); });
            if (q.length >= 3 && !ada) daftar.push({ q: q, kira: kira });
        }
        tambah(bagian.join(', '), false);
        if (bagian.length > 1) tambah(bagian.slice(1).join(', '), true);
        if (bagian.length > 3) tambah(bagian.slice(-2).join(', '), true);
        return daftar;
    }

    /** Singkatan atau nama sehari-hari yang tidak dikenal OpenStreetMap -> nama resminya. Tambahkan sesuai kebutuhan. */
    var SINGKATAN = {
        polindra: 'Politeknik Negeri Indramayu',
        unwir: 'Universitas Wiralodra',
    };
    function perluasSingkatan(teks) {
        return teks.replace(/[a-z0-9]+/gi, function (k) { return SINGKATAN[k.toLowerCase()] || k; });
    }

    /** Koordinat dari ketikan: "-6.4084, 108.2788" atau tautan Google Maps (!3d..!4d.. / @lat,lng / ?q=lat,lng). Selain itu null. */
    function bacaKoordinat(teks) {
        var s = String(teks).trim(), m;
        try { s = decodeURIComponent(s); } catch (e) { /* biarkan apa adanya */ }
        m = s.match(/!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/)                                   // titik tempat
            || s.match(/@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/)                                     // pusat tampilan peta
            || s.match(/[?&](?:q|ll|query|destination)=(-?\d+(?:\.\d+)?)[,+\s]+(-?\d+(?:\.\d+)?)/)
            || s.match(/^(-?\d{1,2}\.\d+)\s*[,;\s]\s*(-?\d{1,3}\.\d+)$/);                          // "lat, lng" polos
        if (!m) return null;
        var la = parseFloat(m[1]), ln = parseFloat(m[2]);
        return isFinite(la) && isFinite(ln) && Math.abs(la) <= 90 && Math.abs(ln) <= 180 ? { lat: la, lng: ln } : null;
    }

    function Picker(root) {
        var q = function (s) { return root.querySelector(s); };
        var mode = root.dataset.mode;                          // 'alamat' | 'lokasi'
        var latEl = q('[data-lat]'), lngEl = q('[data-lng]');
        var cariWrap = q('[data-cari-wrap]'), cariEl = q('[data-cari]'), cariBtn = q('[data-cari-btn]'), hasilEl = q('[data-hasil]');
        var statusEl = q('[data-status]'), kanvas = q('[data-kanvas]');
        var linkEl = q('[data-lihat]'), hapusEl = q('[data-hapus]'), detailsEl = q('details');
        var salinWrap = q('[data-salin-wrap]'), salinBtn = q('[data-salin]');
        var gantiEl = q('[data-ganti]'), calon = null, sibuk = false;
        var utama = root.dataset.utama ? document.querySelector(root.dataset.utama) : null;
        var detail = root.dataset.detail ? document.querySelector(root.dataset.detail) : null;
        var map = null, marker = null, seqBalik = 0, tmrBalik = null;
        var panelEl = q('[data-panel]'), panelNama = q('[data-panel-nama]'), panelAlamat = q('[data-panel-alamat]');
        var panelKoord = q('[data-panel-koordinat]'), panelSalin = q('[data-panel-salin]'), lokasiBtn = q('[data-lokasi-saya]');

        function pesan(teks, galat) {
            statusEl.textContent = teks || '';
            statusEl.className = 'text-xs ' + (galat ? 'text-red-600' : 'text-charcoal/60');
        }

        /** Titik dari kolom lat/lng, atau null bila kosong / bukan angka / di luar rentang. */
        function titik() {
            var la = parseFloat(latEl.value), ln = parseFloat(lngEl.value);
            return isFinite(la) && isFinite(ln) && Math.abs(la) <= 90 && Math.abs(ln) <= 180 ? { lat: la, lng: ln } : null;
        }

        function perbaruiTaut() {
            var t = titik();
            linkEl.classList.toggle('hidden', !t);
            hapusEl.classList.toggle('hidden', !t);
            if (t) linkEl.href = 'https://www.google.com/maps?q=' + t.lat.toFixed(7) + ',' + t.lng.toFixed(7);
        }

        /** Panel "Alamat titik terpilih": nama tempat (bila ada), alamat lengkap, dan koordinat titik saat ini. */
        function panelTampil(alamat, nama, kira) {
            var t = titik();
            if (!panelEl || !t) { if (panelEl) panelEl.classList.add('hidden'); return; }
            panelNama.textContent = nama || '';
            panelNama.classList.toggle('hidden', !nama);
            panelAlamat.textContent = alamat || '';
            panelKoord.textContent = 'Koordinat: ' + t.lat.toFixed(6) + ', ' + t.lng.toFixed(6) + (kira ? ' (perkiraan wilayah, geser penanda ke titik yang tepat)' : '');
            panelEl.classList.remove('hidden');
        }

        function tulis(lat, lng) {
            latEl.value = lat.toFixed(7);
            lngEl.value = lng.toFixed(7);
            perbaruiTaut();
        }

        /** Isi kolom alamat hanya bila masih kosong atau isinya hasil pengisian otomatis sebelumnya (ketikan pengguna tidak ditimpa). */
        function isi(el, nilai) {
            if (!el || !nilai) return;
            if (el.value.trim() === '' || el.dataset.auto === el.value) {
                el.value = nilai;
                el.dataset.auto = nilai;
                el.dispatchEvent(new Event('input', { bubbles: true }));
            }
        }

        function isiAlamat(h) {
            var label = String(h.label || ''), nama = String(h.nama || '');
            if (mode === 'lokasi') {
                isi(utama, (nama || label).slice(0, 255));     // Lokasi Acara: nama tempat bila ada
                if (nama) isi(detail, label.slice(0, 255));    // Patokan / detail: alamat lengkapnya
            } else {
                isi(utama, label.slice(0, 255));
            }
        }

        /** Bila kolom alamat berisi teks lain (ketikan pengguna), tawarkan tombol untuk menggantinya dengan hasil ini. */
        function tawarkanGanti(h) {
            calon = h;
            if (!gantiEl) return;
            var baru = h && utama ? String((mode === 'lokasi' && h.nama) || h.label || '').slice(0, 255) : '';
            gantiEl.classList.toggle('hidden', !baru || utama.value.trim() === baru.trim());
            gantiEl.textContent = 'Ganti isi alamat dengan: ' + (baru.length > 60 ? baru.slice(0, 60) + '…' : baru);
        }

        function ganti() {
            if (!calon || !utama) return;
            utama.value = '';                                  // dikosongkan agar isiAlamat boleh mengisinya
            isiAlamat(calon);
            tawarkanGanti(null);
            pesan('Alamat diganti. Periksa dan lengkapi bila perlu.');
        }

        /** Batalkan pencarian alamat dari titik yang belum selesai, agar tidak menimpa pilihan yang lebih baru. */
        function batalBalik() {
            clearTimeout(tmrBalik);
            seqBalik++;
        }

        function ikon() {
            return L.divIcon({
                className: 'ikes-pin',
                html: '<svg width="30" height="40" viewBox="0 0 30 40" aria-hidden="true"><path d="M15 1C7.3 1 1 7.3 1 15c0 10.5 14 24 14 24s14-13.5 14-24C29 7.3 22.7 1 15 1z" fill="#4A0E17" stroke="#D4AF37" stroke-width="2"/><circle cx="15" cy="15" r="5.5" fill="#D4AF37"/></svg>',
                iconSize: [30, 40],
                iconAnchor: [15, 40],
            });
        }

        function taruhMarker(lat, lng, zoom) {
            if (!map) return;
            if (!marker) {
                marker = L.marker([lat, lng], { draggable: true, icon: ikon(), keyboard: false, title: 'Geser untuk memindahkan titik' }).addTo(map);
                marker.on('dragend', function () {
                    var p = marker.getLatLng();
                    tulis(p.lat, p.lng);
                    cariAlamat(p.lat, p.lng);
                });
            } else {
                marker.setLatLng([lat, lng]);
            }
            if (zoom) map.setView([lat, lng], Math.max(map.getZoom(), zoom)); else map.panTo([lat, lng]);
        }

        /** Titik baru dipilih (klik peta / geser marker / hasil pencarian): simpan koordinat, lalu isi alamat. */
        function pilihTitik(lat, lng, opsi) {
            opsi = opsi || {};
            batalBalik();
            tawarkanGanti(null);
            tulis(lat, lng);
            taruhMarker(lat, lng, opsi.zoom);
            if (opsi.alamat) {
                if (opsi.ketikan && utama && utama.value.trim() === '') {
                    // Hasil perkiraan: ketikan pengguna lebih rinci daripada nama wilayah, jadi itu yang diisikan.
                    utama.value = opsi.ketikan.slice(0, 255);
                } else {
                    isiAlamat(opsi.alamat);
                }
                tawarkanGanti(opsi.alamat);
                panelTampil(opsi.alamat.label, opsi.alamat.nama, !!opsi.ketikan);
                pesan(opsi.ketikan
                    ? 'Titik ini hanya perkiraan wilayah. Geser penanda atau klik peta tepat di lokasi Anda.'
                    : 'Lokasi dipilih. Periksa alamat di atas dan ubah bila perlu.');
            } else {
                cariAlamat(lat, lng);
            }
        }

        /** Alamat dari titik (reverse geocoding), ditunda sebentar agar geseran beruntun hanya memanggil sekali. */
        function cariAlamat(lat, lng) {
            if (!CFG.alamatUrl || !CFG.geocoder) {
                pesan('Titik tersimpan. Isi alamat secara manual.');
                panelTampil('Alamat tidak dicari otomatis. Isi alamat secara manual.', '', false);
                return;
            }
            clearTimeout(tmrBalik);
            var id = ++seqBalik;
            panelTampil('Mencari alamat titik ini…', '', false);
            tmrBalik = setTimeout(async function () {
                pesan('Mencari alamat titik ini…');
                try {
                    var hasil = await geocode('alamat', { lat: lat.toFixed(7), lng: lng.toFixed(7) });
                    if (id !== seqBalik) return;               // titik sudah berpindah lagi
                    if (hasil) {
                        isiAlamat(hasil);
                        tawarkanGanti(hasil);
                        panelTampil(hasil.label, hasil.nama, false);
                        pesan('Titik tersimpan. Periksa alamat di atas dan ubah bila perlu.');
                    } else {
                        panelTampil('Alamat titik ini tidak ditemukan di peta. Isi alamat secara manual.', '', false);
                        pesan('Titik tersimpan, tetapi alamatnya tidak ditemukan. Isi alamat secara manual.');
                    }
                } catch (e) {
                    if (id === seqBalik) {
                        panelTampil('Alamat tidak dapat dimuat sekarang. Titik tetap tersimpan; isi alamat secara manual.', '', false);
                        pesan(e.message + ' Titik tetap tersimpan; isi alamat secara manual.', true);
                    }
                }
            }, 700);
        }

        async function cari() {
            if (sibuk) return;
            var kata = cariEl.value.trim();
            hasilEl.classList.add('hidden');
            hasilEl.replaceChildren();
            if (kata.length < 3) { pesan('Ketik minimal 3 huruf untuk mencari lokasi.', true); return; }

            if (/maps\.app\.goo\.gl|goo\.gl\/maps/i.test(kata)) {
                pesan('Link pendek Google Maps tidak bisa dibaca di sini. Buka link itu di browser, lalu tempel alamat panjang dari bilah alamat browser (memuat angka seperti @-6.40,108.27).', true);
                return;
            }
            var koor = bacaKoordinat(kata);
            if (koor) { pilihTitik(koor.lat, koor.lng, { zoom: 17 }); return; }
            kata = perluasSingkatan(kata);

            sibuk = true;
            cariBtn.disabled = true;
            pesan('Mencari lokasi…');
            try {
                var daftar = [], kira = false, variasi = variasiKata(kata);
                for (var i = 0; i < variasi.length && !daftar.length; i++) {
                    var jawaban = await geocode('cari', { q: variasi[i].q });
                    daftar = Array.isArray(jawaban) ? jawaban : [];
                    kira = variasi[i].kira;
                }
                if (!daftar.length) {
                    pesan('Lokasi tidak ditemukan. Coba nama jalan, kelurahan, kecamatan, atau kota saja, atau klik langsung pada peta.', true);
                    return;
                }
                daftar.forEach(function (h) {
                    var li = document.createElement('li');
                    var b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'w-full text-left px-3 py-2 text-xs hover:bg-gold/10 focus:bg-gold/10 focus:outline-none';
                    if (h.nama) {
                        var n = document.createElement('span');
                        n.className = 'block font-medium text-burgundy';
                        n.textContent = h.nama;
                        b.appendChild(n);
                    }
                    var l = document.createElement('span');
                    l.className = 'block text-charcoal/60';
                    l.textContent = h.label;
                    b.appendChild(l);
                    b.addEventListener('click', function () {
                        hasilEl.classList.add('hidden');
                        pilihTitik(Number(h.lat), Number(h.lng), { zoom: kira ? 15 : 17, alamat: h, ketikan: kira ? kata : null });
                    });
                    li.appendChild(b);
                    hasilEl.appendChild(li);
                });
                hasilEl.classList.remove('hidden');
                pesan(kira
                    ? 'Alamat persisnya tidak ditemukan. Pilih wilayah terdekat di bawah, lalu geser penanda ke titik yang tepat.'
                    : 'Pilih salah satu hasil di bawah.');
            } catch (e) {
                pesan(e.message + ' Anda tetap bisa klik peta atau mengisi alamat dan koordinat secara manual.', true);
            } finally {
                sibuk = false;
                cariBtn.disabled = false;
            }
        }

        /** Salin titik dari peta sumber (mis. Alamat Client) ke peta ini. Alamat teks hanya mengisi kolom yang masih kosong. */
        function salin() {
            var sumber = document.querySelector('[data-peta][data-mode="' + root.dataset.salinDari + '"]');
            var sLat = sumber && sumber.querySelector('[data-lat]'), sLng = sumber && sumber.querySelector('[data-lng]');
            var la = sLat ? parseFloat(sLat.value) : NaN, ln = sLng ? parseFloat(sLng.value) : NaN;
            if (!(isFinite(la) && isFinite(ln) && Math.abs(la) <= 90 && Math.abs(ln) <= 180)) {
                pesan('Titik Alamat Client belum diisi. Tandai dulu titiknya pada peta alamat di atas.', true);
                return;
            }
            hasilEl.classList.add('hidden');
            var sUtama = sumber.dataset.utama ? document.querySelector(sumber.dataset.utama) : null;
            var teks = sUtama ? sUtama.value.trim() : '';
            pilihTitik(la, ln, { zoom: 17, alamat: teks ? { label: teks, nama: '' } : null });
            pesan('Titik disalin dari Alamat Client. Geser penanda bila lokasi acara sedikit berbeda.');
        }

        function dariInputManual() {
            batalBalik();
            tawarkanGanti(null);
            perbaruiTaut();
            var t = titik();
            if (t) { taruhMarker(t.lat, t.lng, 16); cariAlamat(t.lat, t.lng); return; }
            if (panelEl) panelEl.classList.add('hidden');
            if (marker && latEl.value === '' && lngEl.value === '') { marker.remove(); marker = null; }
        }

        function bukaPeta() {
            var awal = titik(), c = CFG.pusat || { lat: -6.3270, lng: 108.3200, zoom: 12 };
            kanvas.classList.remove('hidden');
            map = L.map(kanvas, {
                center: [awal ? awal.lat : c.lat, awal ? awal.lng : c.lng],
                zoom: awal ? 16 : c.zoom,
                scrollWheelZoom: false,                        // gulir halaman tidak boleh "tertangkap" peta
            });

            var galatUbin = 0;
            function ubinGalat() {
                if (++galatUbin === 4) pesan('Sebagian gambar peta gagal dimuat. Pencarian dan input manual tetap bisa dipakai.', true);
            }
            var petaBiasa = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
            }).on('tileerror', ubinGalat);
            // Satelit + label jalan/desa/kecamatan/kota (gaya "hybrid" aplikasi Maps). maxNativeZoom 17 agar tidak muncul kotak "data belum tersedia".
            var esri = 'https://server.arcgisonline.com/ArcGIS/rest/services/';
            var satelit = L.layerGroup([
                L.tileLayer(esri + 'World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, maxNativeZoom: 17, attribution: 'Tiles &copy; Esri &mdash; Esri, Maxar, Earthstar Geographics, dan GIS User Community' }).on('tileerror', ubinGalat),
                L.tileLayer(esri + 'Reference/World_Transportation/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, maxNativeZoom: 17, minZoom: 15, opacity: 0.45 }),
                L.tileLayer(esri + 'Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, maxNativeZoom: 17 }),
            ]);
            satelit.addTo(map);
            L.control.layers({ 'Satelit': satelit, 'Peta': petaBiasa }, null, { position: 'topright', collapsed: false }).addTo(map);

            if (awal) {
                taruhMarker(awal.lat, awal.lng);
                panelTampil(utama && utama.value.trim() ? utama.value.trim() : 'Titik sudah ditandai pada peta.', '', false);
            }
            map.on('click', function (e) { pilihTitik(e.latlng.lat, e.latlng.lng); });
            map.invalidateSize();
            pesan('Klik peta atau geser penanda untuk menandai titik lokasi.');
        }

        // --- Pasang perilaku ---

        // Kolom koordinat berada di dalam <details> yang bisa tertutup: bila isinya tidak valid, buka agar pesan
        // validasi browser tidak "menghilang" (kontrol tersembunyi tidak bisa difokuskan sehingga submit macet).
        root.addEventListener('invalid', function () { if (detailsEl) detailsEl.open = true; }, true);

        latEl.addEventListener('change', dariInputManual);
        lngEl.addEventListener('change', dariInputManual);
        if (gantiEl) gantiEl.addEventListener('click', ganti);
        hapusEl.addEventListener('click', function () {
            batalBalik();
            tawarkanGanti(null);
            latEl.value = '';
            lngEl.value = '';
            if (marker) { marker.remove(); marker = null; }
            perbaruiTaut();
            if (panelEl) panelEl.classList.add('hidden');
            pesan('Titik dihapus.');
        });
        perbaruiTaut();

        if (panelSalin) {
            panelSalin.addEventListener('click', function () {
                var teks = panelAlamat.textContent;
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(teks).then(
                        function () { pesan('Alamat disalin.'); },
                        function () { pesan('Tidak bisa menyalin otomatis. Blok lalu salin alamatnya secara manual.', true); }
                    );
                } else {
                    pesan('Tidak bisa menyalin otomatis. Blok lalu salin alamatnya secara manual.', true);
                }
            });
        }
        if (lokasiBtn && navigator.geolocation) {
            lokasiBtn.classList.remove('hidden');
            lokasiBtn.addEventListener('click', function () {
                pesan('Mengambil lokasi Anda…');
                navigator.geolocation.getCurrentPosition(
                    function (p) { pilihTitik(p.coords.latitude, p.coords.longitude, { zoom: 17 }); },
                    function () { pesan('Lokasi Anda tidak dapat diakses. Izinkan akses lokasi di browser, atau cari/klik peta.', true); },
                    { enableHighAccuracy: true, timeout: 12000 }
                );
            });
        }

        if (salinWrap && salinBtn && root.dataset.salinDari) {
            salinWrap.classList.remove('hidden');
            salinBtn.addEventListener('click', salin);
        }

        // Pencarian tidak butuh peta: selama endpoint aktif, hasil pencarian tetap mengisi koordinat dan alamat.
        if (CFG.cariUrl && CFG.geocoder) {
            cariWrap.classList.remove('hidden');
            cariBtn.addEventListener('click', cari);
            cariEl.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); cari(); }   // jangan kirim form
            });
        } else {
            pesan('Pencarian lokasi tidak aktif. Klik peta atau isi alamat dan koordinat secara manual.');
        }

        pesan('Memuat peta…');
        muatLeaflet().then(bukaPeta).catch(function () {
            pesan('Peta tidak dapat dimuat. Gunakan pencarian, atau isi alamat dan koordinat secara manual.', true);
        });
    }

    function init() {
        document.querySelectorAll('[data-peta]').forEach(function (el) {
            try { new Picker(el); } catch (e) { /* form tetap bisa diisi manual */ }
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();