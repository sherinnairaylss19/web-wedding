<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Pemesanan extends Model
{
    use SoftDeletes; // pesanan dihapus lunak: pembayaran dan riwayatnya tetap utuh untuk laporan

    protected $table = 'pemesanan';
    protected $guarded = [];
    protected $casts = ['tanggal_acara' => 'date', 'lokasi_lat' => 'decimal:7', 'lokasi_lng' => 'decimal:7'];

    public function getRouteKeyName(): string { return 'kode'; }

    /** Tautan peta untuk titik lokasi acara, atau null bila klien tidak menandai titik. */
    public function petaUrl(): ?string { return peta_url($this->lokasi_lat, $this->lokasi_lng); }

    /**
     * Kode pemesanan berikutnya (IKG-TAHUN-NNN) yang dijamin tidak kembar, juga untuk pemesanan bersamaan dan
     * walau ada pesanan yang pernah dihapus. Nomor diambil dari tabel nomor_urut dengan kunci baris
     * (SELECT ... FOR UPDATE): pemanggil kedua menunggu sampai transaksi pemanggil pertama selesai.
     *
     * WAJIB dipanggil di dalam DB::transaction yang juga menyimpan pesanannya, agar kunci bertahan sampai pesanan
     * tersimpan. Bila transaksi gagal, kenaikan nomor ikut dibatalkan sehingga tidak ada nomor yang bolong.
     */
    public static function buatKode(?int $tahun = null): string
    {
        $tahun ??= now()->year;

        // Tahun baru: baris dibuat otomatis mulai dari 0. insertOrIgnore aman bila dua proses membuatnya bersamaan.
        DB::table('nomor_urut')->insertOrIgnore(['tahun' => $tahun, 'terakhir' => 0]);
        $urut = (int) DB::table('nomor_urut')->where('tahun', $tahun)->lockForUpdate()->value('terakhir') + 1;
        DB::table('nomor_urut')->where('tahun', $tahun)->update(['terakhir' => $urut]);

        return sprintf('IKG-%d-%03d', $tahun, $urut);
    }

    public function klien()      { return $this->belongsTo(Klien::class)->withTrashed(); }
    public function detail()     { return $this->hasMany(DetailPemesanan::class); }
    public function pembayaran() { return $this->hasMany(Pembayaran::class)->orderBy('tanggal_bayar'); }
    public function reschedule() { return $this->hasMany(RiwayatReschedule::class)->latest(); }
    /** Pengajuan reschedule dari pelanggan (terbaru dulu); beda dari reschedule() yang mencatat perubahan yang sudah diterapkan admin. */
    public function pengajuanReschedule() { return $this->hasMany(PengajuanReschedule::class)->latest('id'); }
    public function riwayatRincian() { return $this->hasMany(RiwayatRincian::class)->latest(); }
    public function riwayatPembayaran() { return $this->hasMany(RiwayatPembayaran::class)->latest(); }
    public function pengembalian() { return $this->hasMany(Pengembalian::class)->latest('tanggal_pengembalian'); }
    public function invoices()   { return $this->hasMany(Invoice::class)->orderBy('revisi'); }
    /** Invoice terbaru (revisi tertinggi). */
    public function invoice()    { return $this->hasOne(Invoice::class)->latestOfMany('revisi'); }
    public function testimoni()  { return $this->hasOne(Testimoni::class); }
    /** Tahapan persiapan acara (checklist kesiapan), berurutan. Pesanan lama bisa belum punya baris: lihat MilestonePesananService. */
    public function milestone()  { return $this->hasMany(MilestonePesanan::class)->orderBy('urutan')->orderBy('id'); }
    /** Akun pelanggan yang memesan (NULL untuk pesanan lama / tamu). */
    public function pelanggan()  { return $this->belongsTo(Pelanggan::class); }
    /** Bukti transfer dari klien yang menunggu / sudah diverifikasi admin. */
    public function konfirmasiPembayaran() { return $this->hasMany(KonfirmasiPembayaran::class)->latest(); }

    /** Status pesanan yang masih berjalan (dipakai aturan 1 akun = 1 pemesanan aktif). */
    public const STATUS_AKTIF = ['Menunggu Konfirmasi', 'Dikonfirmasi'];

    public function scopeAktif($q) { return $q->whereIn('status_pemesanan', self::STATUS_AKTIF); }

    /** Status pesanan yang boleh diberi testimoni (aturan lengkap: App\Services\KelayakanTestimoniService). */
    public const STATUS_LAYAK_TESTIMONI = ['Selesai'];

    public function statusLayakTestimoni(): bool { return in_array($this->status_pemesanan, self::STATUS_LAYAK_TESTIMONI, true); }

    /** Pesanan yang statusnya layak dan belum punya testimoni (kepemilikan dibatasi lewat relasi akun, mis. $pelanggan->pemesanan()). */
    public function scopeLayakTestimoni($q)
    {
        return $q->whereIn('status_pemesanan', self::STATUS_LAYAK_TESTIMONI)->whereDoesntHave('testimoni');
    }

    /** Pesanan pada tanggal acara tertentu (kolom bertipe date, jadi dibandingkan dengan whereDate). */
    public function scopePadaTanggal($q, $tgl) { return $q->whereDate('tanggal_acara', \Illuminate\Support\Carbon::parse($tgl)->toDateString()); }

    /** Pesanan yang menempati kuota tanggal: semua kecuali Dibatalkan (pesanan batal membebaskan slot). */
    public function scopeMenempatiKuota($q) { return $q->where('status_pemesanan', '!=', 'Dibatalkan'); }

    /**
     * Daftar layanan beserta custom request-nya, satu layanan per baris, untuk pesan WhatsApp:
     *   - Wedding Lengkap x1
     *     Request: warna dekor emas
     */
    public function daftarLayananTeks(): string
    {
        $this->loadMissing('detail.layanan');
        return $this->detail->map(function ($d) {
            $baris = '- ' . ($d->layanan?->nama ?? 'Layanan dihapus') . ' x' . $d->jumlah;
            return $d->custom_request ? $baris . "\n  Request: " . $d->custom_request : $baris;
        })->implode("\n");
    }

    public function terbayar(): int { return (int) $this->pembayaran()->sum('nominal'); }
    public function sisa(): int     { return max(0, $this->total_biaya - $this->terbayar()); }

    /** Total dana yang sudah dikembalikan ke klien (pesanan dibatalkan). */
    public function dikembalikan(): int { return (int) $this->pengembalian()->sum('nominal'); }

    /** Dana masuk yang belum dikembalikan. */
    public function saldoRefund(): int { return max(0, $this->terbayar() - $this->dikembalikan()); }

    public const DANA_HANGUS = 'hangus';           // DP hangus: tetap pemasukan
    public const DANA_DIKELUARKAN = 'dikeluarkan'; // dikembalikan/dikeluarkan: bukan pemasukan

    /** Pesanan dibatalkan yang dananya dikeluarkan dari pemasukan (NULL pada data lama dianggap dikeluarkan). */
    public function dikeluarkanDariPemasukan(): bool
    {
        return $this->status_pemesanan === 'Dibatalkan' && $this->dana_batal !== self::DANA_HANGUS;
    }

    /** Pesanan yang pembayaran/pengembaliannya ikut dihitung sebagai pemasukan: tidak dibatalkan, atau dibatalkan dengan DP hangus. */
    public function scopeDanaDihitung($q)
    {
        return $q->where(fn ($w) => $w->where('status_pemesanan', '!=', 'Dibatalkan')->orWhere('dana_batal', self::DANA_HANGUS));
    }

    /** Kebalikan scopeDanaDihitung: pesanan Dibatalkan yang dananya dikeluarkan dari pemasukan. */
    public function scopeDanaDikeluarkan($q)
    {
        return $q->where('status_pemesanan', 'Dibatalkan')->where(fn ($w) => $w->whereNull('dana_batal')->orWhere('dana_batal', '!=', self::DANA_HANGUS));
    }

    /** Nilai DP menurut kebijakan (config ikes.dp_persen), dibulatkan ke atas. */
    public function dpTarget(): int { return (int) ceil($this->total_biaya * config('ikes.dp_persen') / 100); }

    /** Batas pelunasan = N hari sebelum acara; ikut bergeser otomatis bila tanggal acara di-reschedule. */
    public function batasPelunasan(): \Carbon\CarbonInterface
    {
        return $this->tanggal_acara->copy()->subDays((int) config('ikes.pelunasan_hari'));
    }

    /** Pesanan aktif yang belum lunas dan sudah mencapai batas pelunasan. */
    public function sudahJatuhTempo(): bool
    {
        return in_array($this->status_pemesanan, ['Menunggu Konfirmasi', 'Dikonfirmasi'], true)
            && $this->status_pembayaran !== 'Lunas'
            && today()->gte($this->batasPelunasan());
    }

    /** Sama dengan sudahJatuhTempo(), tetapi sebagai filter query (untuk daftar dan dashboard). */
    public function scopeJatuhTempo($q)
    {
        return $q->whereIn('status_pemesanan', ['Menunggu Konfirmasi', 'Dikonfirmasi'])
            ->where('status_pembayaran', '!=', 'Lunas')
            ->whereDate('tanggal_acara', '<=', today()->addDays((int) config('ikes.pelunasan_hari')));
    }

    /**
     * Hitung ulang status pembayaran dari tabel pembayaran.
     * Bila total terbayar mencapai DP kebijakan, pesanan yang masih "Menunggu Konfirmasi" otomatis menjadi
     * "Dikonfirmasi". Status hanya dinaikkan, tidak pernah diturunkan otomatis.
     */
    public function refreshPembayaran(): void
    {
        $b = $this->terbayar();
        $this->status_pembayaran = ($this->total_biaya > 0 && $b >= $this->total_biaya) ? 'Lunas' : ($b > 0 ? 'DP' : 'Belum Bayar');
        if ($this->status_pemesanan === 'Menunggu Konfirmasi' && $b > 0 && $b >= $this->dpTarget()) {
            $this->status_pemesanan = 'Dikonfirmasi';
        }
        $this->save();
    }

    /** Jenis perubahan yang bisa dikonsultasikan lewat WhatsApp (kunci -> label tombol dan teks pesan). */
    public const JENIS_PERUBAHAN = [
        'paket' => 'Ubah paket / layanan',
        'tanggal' => 'Ubah tanggal acara',
        'lokasi' => 'Ubah lokasi acara',
        'rincian' => 'Ubah rincian (jumlah / custom request)',
    ];

    /** Pesanan yang masih berjalan (belum Selesai / Dibatalkan): hanya ini yang relevan untuk konsultasi perubahan. */
    public function masihBerjalan(): bool { return in_array($this->status_pemesanan, self::STATUS_AKTIF, true); }

    /**
     * Tautan WhatsApp untuk KONSULTASI PERUBAHAN pesanan (paket, jadwal, lokasi, atau rincian). Pelanggan tidak mengubah
     * data transaksi sendiri; permintaan dibicarakan dengan owner, dan pesannya sudah memuat kode pesanan, nama pemesan,
     * dan tanggal acara agar owner langsung menemukan pesanan yang dimaksud.
     */
    public function waUbahUrl(?string $jenis = null): string
    {
        $this->loadMissing('klien');
        // Jenis di luar daftar diabaikan (pesan umum), jadi nilai dari URL/pengguna tidak pernah masuk ke teks pesan.
        $label = self::JENIS_PERUBAHAN[$jenis] ?? null;

        $msg = "Halo Ike's Gallery 👋\nSaya ingin berkonsultasi untuk mengubah pesanan saya "
            . ($label ? "({$label})." : '(paket, jadwal, lokasi, atau rincian).') . "\n\n"
            . "*Kode Pesanan*: {$this->kode}\n*Nama Pemesan*: {$this->klien->nama}\n"
            . '*Tanggal Acara*: ' . tgl_long($this->tanggal_acara)
            . "\n\n*Perubahan yang saya inginkan*:\n- " . ($label ? "{$label}: " : '') . "\n\nMohon bantuannya. Terima kasih 🙏";

        return app(\App\Services\WhatsAppService::class)->urlChatOwner($msg);
    }

    /** Tautan WhatsApp untuk pertanyaan umum tentang pesanan ini (tanpa maksud mengubah apa pun). */
    public function waTanyaUrl(): string
    {
        $this->loadMissing('klien');
        $msg = "Halo Ike's Gallery 👋\nSaya ingin menanyakan pesanan saya.\n\n"
            . "*Kode Pesanan*: {$this->kode}\n*Nama Pemesan*: {$this->klien->nama}\n"
            . '*Tanggal Acara*: ' . tgl_long($this->tanggal_acara) . "\n\nTerima kasih 🙏";

        return app(\App\Services\WhatsAppService::class)->urlChatOwner($msg);
    }

    /**
     * Apakah pesanan ini dibuat oleh akun pelanggan tersebut? Pesanan lama tanpa akun (pelanggan_id kosong) tidak pernah
     * dimiliki siapa pun, dan akun tanpa id (belum login) tidak memiliki apa pun.
     */
    public function milikPelanggan(int|string|null $pelangganId): bool
    {
        return $pelangganId !== null && $this->pelanggan_id !== null && (int) $this->pelanggan_id === (int) $pelangganId;
    }

    /** Tautan click-to-chat WhatsApp owner dengan ringkasan pemesanan (UC-03). */
    public function waUrl(): string
    {
        $this->loadMissing('klien', 'detail.layanan');
        $layanan = $this->daftarLayananTeks();
        $msg = "Halo Ike's Gallery 👋\nSaya sudah mengisi form pemesanan dan ingin berkonsultasi.\n\n"
            . "*Kode Pemesanan*: {$this->kode}\n*Nama*: {$this->klien->nama}\n*Layanan*:\n{$layanan}\n"
            . '*Tanggal Acara*: ' . tgl_long($this->tanggal_acara) . "\n*Lokasi*: {$this->lokasi_acara}\n"
            . ($this->lokasi_detail ? "*Patokan*: {$this->lokasi_detail}\n" : '')
            . ($this->petaUrl() ? "*Titik Peta*: {$this->petaUrl()}\n" : '')
            . '*Estimasi Biaya*: ' . rupiah($this->total_biaya)
            // Catatan umum hanya ada di pesanan lama; pesanan baru memakai custom request per layanan (di daftar layanan).
            . ($this->catatan ? "\n*Catatan*: {$this->catatan}" : '')
            . "\n\nMohon informasinya. Terima kasih 🙏";
        return 'https://wa.me/' . config('ikes.wa_number') . '?text=' . rawurlencode($msg);
    }
}
