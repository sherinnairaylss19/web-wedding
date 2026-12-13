<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Layanan extends Model
{
    protected $table = 'layanan';
    protected $guarded = [];
    protected $casts = ['aktif' => 'boolean', 'unggulan' => 'boolean', 'urutan' => 'integer', 'benefit' => 'array', 'harga_normal' => 'integer'];

    /** Jumlah maksimum layanan unggulan yang tampil di beranda (sesuai grid 4 kolom). */
    public const MAKS_UNGGULAN = 4;

    /** Batas jumlah poin benefit per layanan dan panjang tiap poin (dipakai validasi admin). */
    public const MAKS_BENEFIT = 20;
    public const MAKS_PANJANG_BENEFIT = 150;

    public const HARGA_TETAP = 'tetap';
    public const HARGA_MULAI_DARI = 'mulai_dari';

    /** Jenis harga yang tersedia: kunci disimpan di database, nilai adalah label untuk admin. */
    public const TIPE_HARGA = [
        self::HARGA_TETAP => 'Harga tetap',
        self::HARGA_MULAI_DARI => 'Harga mulai dari (bisa disesuaikan)',
    ];

    /** Hanya layanan yang tampil di katalog publik dan boleh dipesan. Riwayat pesanan lama tetap memakai relasi biasa. */
    public function scopeAktif($q) { return $q->where('aktif', true); }

    /** Layanan yang ditandai admin sebagai unggulan beranda. */
    public function scopeUnggulan($q) { return $q->where('unggulan', true); }

    /** Urutan tampil buatan admin (angka kecil dulu); seri sama diurutkan menurut id agar hasilnya selalu stabil. */
    public function scopeUrut($q) { return $q->orderBy('urutan')->orderBy('id'); }

    /**
     * Rapikan input benefit dari form: pangkas spasi, buang baris kosong dan duplikat (tanpa membedakan huruf besar/kecil),
     * lalu susun ulang indeksnya. Hasil kosong dikembalikan sebagai null agar kolom JSON tidak berisi array kosong.
     */
    public static function bersihkanBenefit(?array $poin): ?array
    {
        $bersih = [];
        foreach ($poin ?? [] as $p) {
            if (is_array($p)) $p = $p['nama'] ?? null;   // item berharga disimpan sebagai {nama, harga, satuan}
            if (!is_string($p)) continue;
            $p = trim(preg_replace('/\s+/u', ' ', $p));
            if ($p === '') continue;
            $kunci = mb_strtolower($p);
            if (!isset($bersih[$kunci])) $bersih[$kunci] = $p;
        }
        return $bersih ? array_values($bersih) : null;
    }

    /**
     * Bentuk simpan kolom benefit: poin tanpa harga tetap berupa teks (data lama tidak berubah), poin berharga berupa
     * {nama, harga, satuan}. Aturan bersih sama dengan bersihkanBenefit(): yang pertama menang untuk nama yang sama.
     */
    public static function susunBenefit(array $items, string $kategori): ?array
    {
        $hasil = [];
        foreach ($items as $item) {
            $nama = self::bersihkanBenefit([$item])[0] ?? null;
            if ($nama === null || isset($hasil[mb_strtolower($nama)])) continue;
            $harga = is_array($item) ? (int) ($item['harga'] ?? 0) : 0;
            $hasil[mb_strtolower($nama)] = $harga > 0
                ? ['nama' => $nama, 'harga' => $harga, 'satuan' => $item['satuan'] ?? self::satuanBenefitBawaan($kategori)]
                : $nama;
        }

        return $hasil ? array_values($hasil) : null;
    }

    public static function satuanBenefitBawaan(string $kategori): string
    {
        return $kategori === 'Catering' ? ItemTambahan::SATUAN_PER_PORSI : ItemTambahan::SATUAN_TETAP;
    }

    /** Benefit bawaan sebagai objek: {nama, harga (null = tidak bernominal), satuan, tipe: 'bawaan'}. */
    public function getItemBenefitAttribute(): array
    {
        return array_map(function ($item) {
            $harga = is_array($item) ? (int) ($item['harga'] ?? 0) : 0;

            return [
                'nama' => self::bersihkanBenefit([$item])[0],
                'harga' => $harga > 0 ? $harga : null,
                'satuan' => (is_array($item) ? ($item['satuan'] ?? null) : null) ?? self::satuanBenefitBawaan((string) $this->kategori),
                'tipe' => 'bawaan',
            ];
        }, self::susunBenefit($this->benefit ?? [], (string) $this->kategori) ?? []);
    }

    /** Daftar benefit yang aman dipakai di view: selalu array berindeks 0.. (kosong bila belum diisi). */
    public function getDaftarBenefitAttribute(): array
    {
        return self::bersihkanBenefit($this->benefit) ?? [];
    }

    /** Apakah harga ini bersifat "mulai dari" (starting price). */
    public function getHargaMulaiDariAttribute(): bool
    {
        return $this->tipe_harga === self::HARGA_MULAI_DARI;
    }

    /** Label jenis harga untuk tampilan admin. */
    public function getTipeHargaLabelAttribute(): string
    {
        return self::TIPE_HARGA[$this->tipe_harga] ?? self::TIPE_HARGA[self::HARGA_TETAP];
    }

    /**
     * Teks harga siap tampil, mis. "Mulai dari Rp 85.000 / pax" atau "Rp 15.000.000".
     * Hanya presentasi: perhitungan pesanan dan invoice tetap memakai kolom numerik `harga`.
     */
    public function getLabelHargaAttribute(): string
    {
        $teks = rupiah($this->harga) . ($this->satuan ? ' ' . trim($this->satuan) : '');
        return $this->harga_mulai_dari ? 'Mulai dari ' . $teks : $teks;
    }

    /** Diskon hanya berlaku bila harga normal terisi dan lebih besar dari harga jual. */
    public function getAdaDiskonAttribute(): bool
    {
        return (int) $this->harga > 0 && (int) $this->harga_normal > (int) $this->harga;
    }

    /** Persen hemat, dibulatkan ke bawah agar tidak melebih-lebihkan; null bila tanpa diskon atau di bawah 1%. */
    public function getPersenHematAttribute(): ?int
    {
        if (!$this->ada_diskon) return null;
        $persen = intdiv(((int) $this->harga_normal - (int) $this->harga) * 100, (int) $this->harga_normal);
        return $persen > 0 ? $persen : null;
    }

    /** Teks lencana kartu: label buatan admin didahulukan, lalu "Rekomendasi" untuk paket unggulan. */
    public function getLencanaAttribute(): ?string
    {
        $label = trim((string) $this->label);
        if ($label !== '') return $label;
        return $this->unggulan ? 'Rekomendasi' : null;
    }

    /** URL foto: URL penuh, id Unsplash (data contoh), atau berkas di storage/public. */
    public function getFotoUrlAttribute(): ?string
    {
        $f = $this->foto;
        if (!$f) return null;
        if (str_starts_with($f, 'http')) return $f;
        if (str_starts_with($f, 'photo-')) return "https://images.unsplash.com/{$f}?auto=format&fit=crop&w=800&q=70";
        return asset('storage/' . $f);
    }

    public const MAKS_FOTO = 10;
    public function fotos() { return $this->hasMany(LayananFoto::class); }
    /** Semua URL foto untuk halaman detail: foto sampul dulu, lalu foto galeri menurut urutan. */
    public function getSemuaFotoAttribute(): array
    {
        $urls = $this->foto_url ? [$this->foto_url] : [];
        foreach ($this->fotos->sortBy([['urutan', 'asc'], ['id', 'asc']]) as $f) $urls[] = $f->url;
        return $urls;
    }
}
