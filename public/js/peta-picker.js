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
 * Pencarian dan pencarian-alamat-dari-titik dilayani server (PetaController -> GeocodingService -> Nominatim), bukan
 * langsung dari browser, agar batas pemakaian Nominatim terpenuhi. Semua teks dari server dipasang lewat textContent.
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
                throw new Error((data && data.pesan) || (galatValidasi && galatValidasi[0]) || 'Pencarian lokasi sedang tidak tersedia.');
            }
            return data || {};
        } catch (e) {
            if (e.name === 'AbortError') throw new Error('Pencarian terlalu lama.');
            if (e instanceof TypeError) throw new Error('Tidak dapat terhubung ke layanan pencarian.');
            throw e;
        } finally {
            clearTimeout(timer);
        }
    }

    function Picker(root) {
        var q = function (s) { return root.querySelector(s); };
        var mode = root.dataset.mode;                          // 'alamat' | 'lokasi'
        var latEl = q('[data-lat]'), lngEl = q('[data-lng]');
        var cariWrap = q('[data-cari-wrap]'), cariEl = q('[data-cari]'), cariBtn = q('[data-cari-btn]'), hasilEl = q('[data-hasil]');
        var statusEl = q('[data-status]'), kanvas = q('[data-kanvas]');
        var linkEl = q('[data-lihat]'), hapusEl = q('[data-hapus]'), detailsEl = q('details');
        var salinWrap = q('[data-salin-wrap]'), salinBtn = q('[data-salin]');
        var utama = root.dataset.utama ? document.querySelector(root.dataset.utama) : null;
        var detail = root.dataset.detail ? document.querySelector(root.dataset.detail) : null;
        var map = null, marker = null, seqBalik = 0, tmrBalik = null;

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
            tulis(lat, lng);
            taruhMarker(lat, lng, opsi.zoom);
            if (opsi.alamat) {
                isiAlamat(opsi.alamat);
                pesan('Lokasi dipilih. Periksa alamat di atas dan ubah bila perlu.');
            } else {
                cariAlamat(lat, lng);
            }
        }

        /** Alamat dari titik (reverse geocoding), ditunda sebentar agar geseran beruntun hanya memanggil sekali. */
        function cariAlamat(lat, lng) {
            if (!CFG.alamatUrl || !CFG.geocoder) {
                pesan('Titik tersimpan. Isi alamat secara manual.');
                return;
            }
            clearTimeout(tmrBalik);
            var id = ++seqBalik;
            tmrBalik = setTimeout(async function () {
                pesan('Mencari alamat titik ini…');
                try {
                    var d = await ambil(CFG.alamatUrl + '?lat=' + lat.toFixed(7) + '&lng=' + lng.toFixed(7));
                    if (id !== seqBalik) return;               // titik sudah berpindah lagi
                    if (d.hasil) {
                        isiAlamat(d.hasil);
                        pesan('Titik tersimpan. Alamat terisi otomatis; periksa dan ubah bila perlu.');
                    } else {
                        pesan('Titik tersimpan, tetapi alamatnya tidak ditemukan. Isi alamat secara manual.');
                    }
                } catch (e) {
                    if (id === seqBalik) pesan(e.message + ' Titik tetap tersimpan; isi alamat secara manual.', true);
                }
            }, 700);
        }

        async function cari() {
            var kata = cariEl.value.trim();
            hasilEl.classList.add('hidden');
            hasilEl.replaceChildren();
            if (kata.length < 3) { pesan('Ketik minimal 3 huruf untuk mencari lokasi.', true); return; }

            cariBtn.disabled = true;
            pesan('Mencari lokasi…');
            try {
                var d = await ambil(CFG.cariUrl + '?q=' + encodeURIComponent(kata));
                var daftar = Array.isArray(d.hasil) ? d.hasil : [];
                if (!daftar.length) {
                    pesan('Lokasi tidak ditemukan. Coba kata kunci lain, klik langsung pada peta, atau isi manual.', true);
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
                        pilihTitik(Number(h.lat), Number(h.lng), { zoom: 17, alamat: h });
                    });
                    li.appendChild(b);
                    hasilEl.appendChild(li);
                });
                hasilEl.classList.remove('hidden');
                pesan('Pilih salah satu hasil di bawah.');
            } catch (e) {
                pesan(e.message + ' Anda tetap bisa klik peta atau mengisi alamat dan koordinat secara manual.', true);
            } finally {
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
            perbaruiTaut();
            var t = titik();
            if (t) { taruhMarker(t.lat, t.lng, 16); return; }
            if (marker && latEl.value === '' && lngEl.value === '') { marker.remove(); marker = null; }
        }

        function bukaPeta() {
            var awal = titik(), c = CFG.pusat || { lat: -6.2088, lng: 106.8456, zoom: 12 };
            kanvas.classList.remove('hidden');
            map = L.map(kanvas, {
                center: [awal ? awal.lat : c.lat, awal ? awal.lng : c.lng],
                zoom: awal ? 16 : c.zoom,
                scrollWheelZoom: false,                        // gulir halaman tidak boleh "tertangkap" peta
            });

            var galatUbin = 0;
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
            }).on('tileerror', function () {
                if (++galatUbin === 4) pesan('Sebagian gambar peta gagal dimuat. Pencarian dan input manual tetap bisa dipakai.', true);
            }).addTo(map);

            if (awal) taruhMarker(awal.lat, awal.lng);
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
        hapusEl.addEventListener('click', function () {
            latEl.value = '';
            lngEl.value = '';
            if (marker) { marker.remove(); marker = null; }
            perbaruiTaut();
            pesan('Titik dihapus.');
        });
        perbaruiTaut();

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
