{{-- Peta baca-saja untuk titik yang tersimpan (Leaflet). Tampilan awal satelit dengan label seperti aplikasi Maps, bisa diganti ke peta biasa. Tidak merender apa pun bila koordinat kosong. --}}
@props(['lat' => null, 'lng' => null])
@if ($lat !== null && $lng !== null)
    <div {{ $attributes->merge(['class' => 'peta-kanvas h-56 rounded-xl border border-gold/30 overflow-hidden']) }} data-peta-lihat data-lat="{{ $lat }}" data-lng="{{ $lng }}" role="img" aria-label="Peta titik lokasi"></div>
    @once
        @push('scripts')
            <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
            <script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
            <script>
            document.querySelectorAll('[data-peta-lihat]').forEach(el => {
                if (!window.L) { el.textContent = 'Peta tidak dapat dimuat. Gunakan tautan "Lihat di peta".'; el.classList.add('p-4', 'text-xs'); return; }
                const titik = [parseFloat(el.dataset.lat), parseFloat(el.dataset.lng)];
                const map = L.map(el, { center: titik, zoom: 16, scrollWheelZoom: false });

                // Peta biasa (OpenStreetMap)
                const peta = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' });

                // Satelit + label desa/kecamatan/kota + jalan (gaya "hybrid" aplikasi Maps).
                // maxNativeZoom 17: di zoom lebih dekat gambar diperbesar, agar tidak muncul kotak "Map data not yet available".
                const esri = 'https://server.arcgisonline.com/ArcGIS/rest/services/';
                const satelit = L.layerGroup([
                    L.tileLayer(esri + 'World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, maxNativeZoom: 17, attribution: 'Tiles &copy; Esri &mdash; Esri, Maxar, Earthstar Geographics, dan GIS User Community' }),
                    L.tileLayer(esri + 'Reference/World_Transportation/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, maxNativeZoom: 17 }),
                    L.tileLayer(esri + 'Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, maxNativeZoom: 17 }),
                ]);
                satelit.addTo(map);
                L.control.layers({ 'Satelit': satelit, 'Peta': peta }, null, { position: 'topright', collapsed: false }).addTo(map);

                L.marker(titik, { keyboard: false, icon: L.divIcon({ className: 'ikes-pin', iconSize: [30, 40], iconAnchor: [15, 40],
                    html: '<svg width="30" height="40" viewBox="0 0 30 40"><path d="M15 1C7.3 1 1 7.3 1 15c0 10.5 14 24 14 24s14-13.5 14-24C29 7.3 22.7 1 15 1z" fill="#4A0E17" stroke="#D4AF37" stroke-width="2"/><circle cx="15" cy="15" r="5.5" fill="#D4AF37"/></svg>' }) }).addTo(map);
            });
            </script>
        @endpush
    @endonce
@endif