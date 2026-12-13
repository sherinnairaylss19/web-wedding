<?php

namespace App\Services;

use App\Models\ItemTambahan;
use App\Models\Layanan;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya tempat perhitungan harga pesanan dari pilihan klien (dipakai pratinjau dan penyimpanan).
 * Harga selalu diambil dari database; harga/subtotal kiriman browser tidak pernah dipakai.
 *
 * Rumus per baris: subtotal = jumlah x harga layanan + penyesuaian.
 *  - benefit bawaan berharga yang dihapus   : mengurangi
 *  - add-on katalog (item_tambahan) dipilih : menambah
 *  - 'per_porsi' dikali jumlah, 'tetap' sekali per baris
 * "perlu_penawaran" HANYA bila ada item di luar katalog (diketik manual); admin lalu menetapkan harganya lewat ubah
 * rincian pesanan. Menghapus benefit bawaan yang tidak bernominal tidak mengubah angka dan tidak perlu penawaran.
 */
class KalkulasiHargaService
{
    public const MAKS_JUMLAH = 100000;

    /**
     * Ubah item tervalidasi menjadi baris detail_pemesanan yang sudah dihitung. Baris dengan layanan sama digabung.
     *
     * @param  array<int, array{layanan_id: int|string, jumlah: int|string, custom_request?: ?string, custom_benefits?: ?array}>  $items
     */
    public function susun(array $items): Collection
    {
        $layanan = Layanan::aktif()->whereIn('id', collect($items)->pluck('layanan_id'))->get()->keyBy('id');

        $tambahan = ItemTambahan::aktif()->get();

        return collect($items)->groupBy('layanan_id')->map(function ($rows, $id) use ($layanan, $tambahan) {
            $l = $layanan->get((int) $id);
            if (! $l) {
                throw ValidationException::withMessages(['items' => 'Salah satu layanan yang dipilih sudah tidak tersedia.']);
            }
            $permintaan = $rows->pluck('custom_request')->map(fn ($r) => trim((string) $r))->filter()->unique()->implode("\n");
            $jumlah = $this->jumlahEfektif($l, (int) $rows->sum('jumlah'));
            $harga = (int) $l->harga;
            $benefit = $this->bandingkanBenefit($l->daftar_benefit, $this->benefitDipilih($rows->all(), $l->daftar_benefit));
            $rincian = $this->rincian($l, $benefit, $tambahan);
            $penyesuaian = self::penyesuaian($rincian['item'], $jumlah);

            return [
                'layanan' => $l,
                'jumlah' => $jumlah,
                'harga_satuan' => $harga,
                'penyesuaian' => $penyesuaian,
                'subtotal' => $jumlah * $harga + $penyesuaian,
                'custom_request' => $permintaan !== '' ? $permintaan : null,
                'custom_benefits' => $benefit['custom_benefits'],
                'rincian_harga' => $rincian,
            ];
        })->values();
    }

    /** Paket Wedding selalu 1; Catering mengikuti porsi/box. */
    public function jumlahEfektif(Layanan $l, int $jumlah): int
    {
        return $l->kategori === 'Wedding' ? 1 : max(1, min(self::MAKS_JUMLAH, $jumlah));
    }

    public function total(Collection $baris): int
    {
        return (int) $baris->sum('subtotal');
    }

    /** Rincian untuk baris tanpa perubahan benefit (mis. layanan yang ditambahkan admin). */
    public function rincianKatalog(Layanan $l): array
    {
        return $this->rincian($l, $this->bandingkanBenefit($l->daftar_benefit, null), collect());
    }

    /** Selisih harga dari potret item (rincian_harga.item) untuk jumlah tertentu; dipakai lagi saat admin mengubah jumlah. */
    public static function penyesuaian(array $item, int $jumlah): int
    {
        $total = 0;
        foreach ($item as $i) {
            $arah = ['ditambah' => 1, 'dihapus' => -1][$i['status']] ?? 0;
            $total += $arah * (int) $i['harga'] * ($i['satuan'] === ItemTambahan::SATUAN_PER_PORSI ? $jumlah : 1);
        }

        return $total;
    }

    /**
     * Potret saat memesan. jumlah, harga_satuan, dan subtotal sengaja tidak disalin: kolom tabel tetap sumber angkanya,
     * sehingga tidak ada dua angka yang bisa berbeda setelah admin mengubah rincian.
     */
    private function rincian(Layanan $l, array $benefit, Collection $tambahan): array
    {
        $item = $this->rincianItem($l, $benefit, $tambahan);

        return [
            'harga_katalog' => (int) $l->harga,
            'satuan' => (string) $l->satuan,
            'tipe_harga' => $l->tipe_harga ?? Layanan::HARGA_TETAP,
            'benefit_katalog' => $l->daftar_benefit,
            'ditambah' => $benefit['ditambah'],
            'dihapus' => $benefit['dihapus'],
            'item' => $item,
            'perlu_penawaran' => in_array('custom', array_column($item, 'tipe'), true),
        ];
    }

    /**
     * Potret tiap item: {nama, tipe: bawaan|addon|custom, harga, satuan, status: termasuk|ditambah|dihapus}.
     * Item dikenali dari namanya (tanpa membedakan huruf besar/kecil); harganya selalu dari database.
     */
    private function rincianItem(Layanan $l, array $benefit, Collection $tambahan): array
    {
        $kunci = fn (string $n) => mb_strtolower($n);
        $bawaan = collect($l->item_benefit)->keyBy(fn ($i) => $kunci($i['nama']));
        $addon = $tambahan->filter(fn (ItemTambahan $t) => $t->berlakuUntuk($l))
            ->keyBy(fn (ItemTambahan $t) => $kunci(Layanan::bersihkanBenefit([$t->nama])[0]));
        $baris = fn (string $nama, string $tipe, ?int $harga, ?string $satuan, string $status)
            => compact('nama', 'tipe', 'harga', 'satuan', 'status');

        $hasil = [];
        foreach ($benefit['custom_benefits'] ?? $l->daftar_benefit as $nama) {
            if ($b = $bawaan->get($kunci($nama))) {
                $hasil[] = $baris($nama, 'bawaan', $b['harga'], $b['satuan'], 'termasuk');
            } elseif ($t = $addon->get($kunci($nama))) {
                $hasil[] = $baris($t->nama, 'addon', $t->harga, $t->satuan, 'ditambah');
            } else {
                $hasil[] = $baris($nama, 'custom', null, null, 'ditambah');
            }
        }
        foreach ($benefit['dihapus'] as $nama) {
            $b = $bawaan->get($kunci($nama));
            $hasil[] = $baris($nama, 'bawaan', $b['harga'] ?? null, $b['satuan'] ?? null, 'dihapus');
        }

        return $hasil;
    }

    /**
     * Daftar benefit pilihan klien dari beberapa baris layanan yang sama. null = tidak ada baris yang mengubah benefit.
     * Dua daftar yang berbeda ditolak: menggabungkannya bisa memunculkan lagi poin yang sudah dihapus klien.
     */
    public function benefitDipilih(array $rows, array $katalog = []): ?array
    {
        if (! array_filter($rows, fn ($r) => is_array($r['custom_benefits'] ?? null))) return null;

        $daftar = [];
        foreach ($rows as $row) {
            // Baris tanpa daftar = memakai benefit katalog; ikut dibandingkan agar tidak diam-diam ditimpa baris lain.
            $poin = is_array($row['custom_benefits'] ?? null) ? (Layanan::bersihkanBenefit($row['custom_benefits']) ?? []) : $katalog;
            $kunci = array_map('mb_strtolower', $poin);
            sort($kunci);
            $daftar[json_encode($kunci)] = $poin;
        }
        if (count($daftar) > 1) {
            throw ValidationException::withMessages(['items' => 'Layanan yang sama diisi dengan daftar benefit yang berbeda. Gabungkan menjadi satu baris.']);
        }

        return reset($daftar);
    }

    /**
     * Bandingkan pilihan klien dengan katalog, tanpa membedakan huruf besar/kecil dan urutan.
     * custom_benefits null = sama dengan katalog; [] = klien menghapus semua poin. Poin yang disunting tercatat
     * sebagai satu "dihapus" dan satu "ditambah".
     */
    public function bandingkanBenefit(array $katalog, ?array $pilihan): array
    {
        if ($pilihan === null) {
            return ['custom_benefits' => null, 'ditambah' => [], 'dihapus' => []];
        }
        $pilihan = Layanan::bersihkanBenefit($pilihan) ?? [];
        $selisih = fn (array $a, array $b) => array_values(array_filter(
            $a, fn ($p) => ! in_array(mb_strtolower($p), array_map('mb_strtolower', $b), true)
        ));
        $ditambah = $selisih($pilihan, $katalog);
        $dihapus = $selisih($katalog, $pilihan);

        return ['custom_benefits' => $ditambah || $dihapus ? $pilihan : null, 'ditambah' => $ditambah, 'dihapus' => $dihapus];
    }
}
