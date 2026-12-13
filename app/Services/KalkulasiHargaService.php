<?php

namespace App\Services;

use App\Models\Layanan;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya tempat perhitungan harga pesanan dari pilihan klien (dipakai pratinjau dan penyimpanan).
 * Harga selalu diambil dari database; harga/subtotal kiriman browser tidak pernah dipakai.
 *
 * Benefit tidak punya harga per poin, jadi mengubah benefit TIDAK mengubah angka. Baris yang benefit-nya berbeda dari
 * katalog ditandai "perlu_penawaran"; admin menyesuaikan harganya lewat ubah rincian pesanan.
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

        return collect($items)->groupBy('layanan_id')->map(function ($rows, $id) use ($layanan) {
            $l = $layanan->get((int) $id);
            if (! $l) {
                throw ValidationException::withMessages(['items' => 'Salah satu layanan yang dipilih sudah tidak tersedia.']);
            }
            $permintaan = $rows->pluck('custom_request')->map(fn ($r) => trim((string) $r))->filter()->unique()->implode("\n");
            $jumlah = $this->jumlahEfektif($l, (int) $rows->sum('jumlah'));
            $harga = (int) $l->harga;
            $benefit = $this->bandingkanBenefit($l->daftar_benefit, $this->benefitDipilih($rows->all()));

            return [
                'layanan' => $l,
                'jumlah' => $jumlah,
                'harga_satuan' => $harga,
                'subtotal' => $jumlah * $harga,
                'custom_request' => $permintaan !== '' ? $permintaan : null,
                'custom_benefits' => $benefit['custom_benefits'],
                'rincian_harga' => $this->rincian($l, $benefit),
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
        return $this->rincian($l, $this->bandingkanBenefit($l->daftar_benefit, null));
    }

    /**
     * Potret saat memesan. jumlah, harga_satuan, dan subtotal sengaja tidak disalin: kolom tabel tetap sumber angkanya,
     * sehingga tidak ada dua angka yang bisa berbeda setelah admin mengubah rincian.
     */
    private function rincian(Layanan $l, array $benefit): array
    {
        return [
            'harga_katalog' => (int) $l->harga,
            'satuan' => (string) $l->satuan,
            'tipe_harga' => $l->tipe_harga ?? Layanan::HARGA_TETAP,
            'benefit_katalog' => $l->daftar_benefit,
            'ditambah' => $benefit['ditambah'],
            'dihapus' => $benefit['dihapus'],
            'perlu_penawaran' => $benefit['custom_benefits'] !== null,
        ];
    }

    /**
     * Daftar benefit pilihan klien dari beberapa baris layanan yang sama. null = tidak ada baris yang mengubah benefit.
     * Dua daftar yang berbeda ditolak: menggabungkannya bisa memunculkan lagi poin yang sudah dihapus klien.
     */
    public function benefitDipilih(array $rows): ?array
    {
        $daftar = [];
        foreach ($rows as $row) {
            if (! is_array($row['custom_benefits'] ?? null)) continue;
            $poin = Layanan::bersihkanBenefit($row['custom_benefits']) ?? [];
            $kunci = array_map('mb_strtolower', $poin);
            sort($kunci);
            $daftar[json_encode($kunci)] = $poin;
        }
        if (count($daftar) > 1) {
            throw ValidationException::withMessages(['items' => 'Layanan yang sama diisi dengan daftar benefit yang berbeda. Gabungkan menjadi satu baris.']);
        }

        return $daftar ? reset($daftar) : null;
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
