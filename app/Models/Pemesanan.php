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
    protected $casts = ['tanggal_acara' => 'date', 'lokasi_lat' => 'decimal:7', 'lokasi_lng' => 'decimal:7', 'dibatalkan_pada' => 'datetime', 'soft_lock_sampai' => 'datetime'];

    /** Nilai dibatalkan_oleh untuk pembatalan mandiri (NULL = dibatalkan admin lewat panel / data lama). */
    public const DIBATALKAN_PELANGGAN = 'pelanggan';
    /** Nilai dibatalkan_oleh untuk pelepasan otomatis karena batas waktu pembayaran DP (soft-lock) terlewati. */
    public const DIBATALKAN_SISTEM = 'sistem';

    public function getRouteKeyName(): string { return 'kode'; }

    /**
     * VA dinamis yang masih menunggu ikut ditutup saat total pesanan berubah (nominal VA tidak lagi sesuai) atau pesanan dibatalkan.
     * Dipasang di model agar berlaku untuk SEMUA jalur (ubahRincian admin, pembatalan admin/pelanggan, pelepasan otomatis), bukan hanya satu
     * controller. Tanpa VA aktif hanya satu query ringan dan gateway tidak disentuh; kegagalan gateway dilaporkan, tidak dilempar.
     */
    protected static function booted(): void
    {
        static::updated(function (Pemesanan $p) {
            if ($p->wasChanged('total_biaya') || ($p->wasChanged('status_pemesanan') && $p->status_pemesanan === 'Dibatalkan')) {
                app(\App\Services\VirtualAccountDinamisService::class)->batalkanAktifPesanan($p);
            }
        });
    }

    /** Pesan untuk klien selama harga belum final. */
    public const PESAN_MENUNGGU_HARGA = 'Pesanan ini menunggu penetapan harga dari admin karena ada item tambahan di luar katalog. Pembayaran DP dan konfirmasi pesanan dibuka setelah harga final ditetapkan.';

    /** Masih ada baris layanan berpenanda perlu_penawaran (apa pun status pesanannya). */
    public function perluPenawaran(): bool
    {
        return $this->relationLoaded('detail')
            ? $this->detail->contains(fn (DetailPemesanan $d) => $d->perluPenawaran())
            : $this->detail()->menungguPenawaran()->exists();
    }

    /** Pesanan yang masih berjalan dan harganya belum final: DP dan konfirmasi ditahan. */
    public function menungguHarga(): bool { return $this->masihBerjalan() && $this->perluPenawaran(); }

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
    /** Kotak diskusi pesanan (pesan pelanggan dan admin), kronologis dari yang terlama. Pengelolaan: App\Services\DiskusiPesananService. */
    public function diskusi()    { return $this->hasMany(DiskusiPesanan::class)->orderBy('created_at')->orderBy('id'); }
    /** Akun pelanggan yang memesan (NULL untuk pesanan lama / tamu). */
    public function pelanggan()  { return $this->belongsTo(Pelanggan::class); }
    /** Bukti transfer dari klien yang menunggu / sudah diverifikasi admin. */
    public function konfirmasiPembayaran() { return $this->hasMany(KonfirmasiPembayaran::class)->latest(); }
    /** Tagihan Virtual Account dinamis dari gateway (terbaru dulu). Dibuat/dibatalkan oleh App\Services\VirtualAccountDinamisService. */
    public function transaksiPembayaran() { return $this->hasMany(TransaksiPembayaran::class)->latest('id'); }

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
     * Pesanan yang soft-lock-nya sudah lewat dan boleh dilepas otomatis. Hard-lock tercermin di sini sebagai syarat yang TIDAK boleh ada:
     * status masih Menunggu Konfirmasi (bukan Dikonfirmasi/Selesai), status pembayaran Belum Bayar, tidak ada pembayaran, dan tidak ada
     * bukti transfer yang menunggu/diterima (bukti yang ditolak admin tidak mengunci). soft_lock_sampai NULL (pesanan lama) tidak pernah ikut.
     */
    public function scopeKedaluwarsaSoftLock($q)
    {
        // Pesanan yang menunggu harga tidak pernah dilepas: klien belum bisa membayar.
        return $q->whereDoesntHave('detail', fn ($d) => $d->menungguPenawaran())
            ->where('status_pemesanan', 'Menunggu Konfirmasi')
            ->where('status_pembayaran', 'Belum Bayar')
            ->whereNotNull('soft_lock_sampai')
            ->where('soft_lock_sampai', '<=', now())
            ->whereDoesntHave('pembayaran')
            ->whereDoesntHave('konfirmasiPembayaran', fn ($w) => $w->where('status', '!=', KonfirmasiPembayaran::DITOLAK))
            // VA dinamis yang masih menunggu dan belum kedaluwarsa melindungi pesanan: pelanggan mungkin sedang membayar. VA yang sudah
            // kedaluwarsa atau dibatalkan tidak melindungi.
            ->whereDoesntHave('transaksiPembayaran', fn ($w) => $w->aktif());
    }

    /**
     * Pesanan yang SEDANG dalam masa soft-lock (kebalikan scopeKedaluwarsaSoftLock): menunggu DP, belum ada pembayaran maupun bukti yang
     * menunggu/diterima, dan tenggatnya belum lewat. Dipakai ringkasan keterisian kuota di panel admin (gabungkan dengan menempatiKuota()).
     */
    public function scopeSedangSoftLock($q)
    {
        return $q->whereDoesntHave('detail', fn ($d) => $d->menungguPenawaran())
            ->where('status_pemesanan', 'Menunggu Konfirmasi')
            ->where('status_pembayaran', 'Belum Bayar')
            ->whereNotNull('soft_lock_sampai')
            ->where('soft_lock_sampai', '>', now())
            ->whereDoesntHave('pembayaran')
            ->whereDoesntHave('konfirmasiPembayaran', fn ($w) => $w->where('status', '!=', KonfirmasiPembayaran::DITOLAK))
            // Pesanan dengan VA dinamis aktif dihitung terkunci (lihat terkunciKeras() dan scopeSudahTerkunci()), bukan soft-lock.
            ->whereDoesntHave('transaksiPembayaran', fn ($w) => $w->aktif());
    }

    /** Pesanan dengan hard-lock (lihat terkunciKeras()) sebagai filter query. Gabungkan dengan menempatiKuota() agar pesanan Dibatalkan tidak ikut. */
    public function scopeSudahTerkunci($q)
    {
        return $q->where(fn ($w) => $w->where('status_pemesanan', '!=', 'Menunggu Konfirmasi')
            ->orWhere('status_pembayaran', '!=', 'Belum Bayar')
            ->orWhereHas('pembayaran')
            ->orWhereHas('konfirmasiPembayaran', fn ($k) => $k->where('status', '!=', KonfirmasiPembayaran::DITOLAK))
            ->orWhereHas('transaksiPembayaran', fn ($t) => $t->aktif()));
    }

    /**
     * Hard-lock: pesanan sudah dibayar, punya bukti pembayaran yang menunggu/diterima, atau sudah dikonfirmasi/selesai. Tidak pernah dilepas otomatis.
     * Daftar admin memuat penanda ada_pembayaran / ada_bukti_aktif lewat withExists (tanpa N+1); di tempat lain dihitung dengan query.
     */
    public function terkunciKeras(): bool
    {
        if ($this->status_pemesanan !== 'Menunggu Konfirmasi' || $this->status_pembayaran !== 'Belum Bayar') {
            return true;
        }

        $adaPembayaran = array_key_exists('ada_pembayaran', $this->attributes)
            ? (bool) $this->attributes['ada_pembayaran']
            : $this->pembayaran()->exists();
        if ($adaPembayaran) {
            return true;
        }

        $adaBukti = array_key_exists('ada_bukti_aktif', $this->attributes)
            ? (bool) $this->attributes['ada_bukti_aktif']
            : $this->konfirmasiPembayaran()->where('status', '!=', KonfirmasiPembayaran::DITOLAK)->exists();
        if ($adaBukti) {
            return true;
        }

        // VA dinamis yang masih menunggu dan belum kedaluwarsa juga mengunci: pelanggan bisa saja sedang membayar. Penanda ada_va_aktif dimuat
        // daftar admin lewat withExists; di tempat lain dihitung dengan query.
        return array_key_exists('ada_va_aktif', $this->attributes)
            ? (bool) $this->attributes['ada_va_aktif']
            : $this->transaksiPembayaran()->aktif()->exists();
    }

    /** Hard-lock yang satu-satunya penyebabnya VA dinamis aktif: belum ada pembayaran maupun bukti transfer yang menunggu/diterima. */
    private function terkunciHanyaKarenaVa(): bool
    {
        return ! $this->pembayaran()->exists()
            && ! $this->konfirmasiPembayaran()->where('status', '!=', KonfirmasiPembayaran::DITOLAK)->exists();
    }

    public const KUNCI_SOFT = 'soft-lock';
    public const KUNCI_KERAS = 'terkunci';
    public const KUNCI_BERAKHIR = 'berakhir';
    public const KUNCI_TANPA = 'tanpa-tenggat';
    public const KUNCI_DILEPAS = 'dilepas';
    public const KUNCI_HARGA = 'menunggu-harga';

    /**
     * Status kunci jadwal (slot tanggal) pesanan ini untuk panel admin.
     *
     * @return array{kode: string, label: string, warna: string, keterangan: string, tenggat: ?\Illuminate\Support\Carbon}
     *         warna = akhiran kelas badge (amber/green/red/gray); tenggat hanya terisi untuk soft-lock (aktif atau sudah berakhir).
     */
    public function statusKunci(): array
    {
        if ($this->status_pemesanan === 'Dibatalkan') {
            $sistem = $this->dibatalkan_oleh === self::DIBATALKAN_SISTEM;

            return ['kode' => self::KUNCI_DILEPAS, 'label' => $sistem ? 'Dilepas Otomatis' : 'Slot Dilepas', 'warna' => 'gray', 'tenggat' => null,
                'keterangan' => $sistem
                    ? 'Soft-lock berakhir tanpa pembayaran DP, sehingga pesanan dibatalkan otomatis dan slot tanggal dilepas.'
                    : 'Pesanan dibatalkan, sehingga tidak lagi menempati slot tanggal.'];
        }

        if ($this->terkunciKeras()) {
            $sebab = match (true) {
                $this->status_pemesanan === 'Selesai' => 'Pesanan sudah selesai.',
                $this->status_pemesanan === 'Dikonfirmasi' => 'Pesanan sudah dikonfirmasi.',
                $this->status_pembayaran !== 'Belum Bayar' => 'Pembayaran sudah tercatat.',
                $this->terkunciHanyaKarenaVa() => 'Ada Virtual Account aktif yang menunggu pembayaran.',
                default => 'Ada pembayaran atau bukti pembayaran yang menunggu atau sudah diterima.',
            };

            return ['kode' => self::KUNCI_KERAS, 'label' => 'Terkunci Konfirmasi', 'warna' => 'green', 'tenggat' => null,
                'keterangan' => $sebab . ' Slot tanggal tidak dilepas otomatis.'];
        }

        if ($this->perluPenawaran()) {
            return ['kode' => self::KUNCI_HARGA, 'label' => 'Menunggu Penetapan Harga', 'warna' => 'amber', 'tenggat' => null,
                'keterangan' => 'Ada item di luar katalog yang belum diberi harga. Slot tanggal tetap ditahan dan tenggat DP baru berjalan setelah harga ditetapkan.'];
        }

        if ($this->soft_lock_sampai === null) {
            return ['kode' => self::KUNCI_TANPA, 'label' => 'Tanpa Soft-Lock', 'warna' => 'gray', 'tenggat' => null,
                'keterangan' => 'Pesanan tanpa tenggat soft-lock (data lama atau soft-lock nonaktif), sehingga tidak dilepas otomatis.'];
        }

        if ($this->soft_lock_sampai->isFuture()) {
            return ['kode' => self::KUNCI_SOFT, 'label' => 'Soft-Lock / Menunggu DP', 'warna' => 'amber', 'tenggat' => $this->soft_lock_sampai,
                'keterangan' => 'Slot tanggal ditahan sementara. Pesanan dibatalkan otomatis bila bukti pembayaran DP tidak masuk sebelum tenggat.'];
        }

        return ['kode' => self::KUNCI_BERAKHIR, 'label' => 'Soft-Lock Berakhir', 'warna' => 'red', 'tenggat' => $this->soft_lock_sampai,
            'keterangan' => 'Tenggat terlewati tanpa pembayaran; pesanan akan dilepas otomatis oleh sistem.'];
    }

    /** Masih dalam masa soft-lock: menunggu pembayaran DP, belum ada bukti, dan tenggat belum lewat. */
    public function dalamSoftLock(): bool
    {
        return $this->soft_lock_sampai !== null && $this->soft_lock_sampai->isFuture() && ! $this->terkunciKeras() && ! $this->perluPenawaran();
    }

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
            if ($d->custom_request) {
                $baris .= "\n  Request: " . $d->custom_request;
            }
            $selisih = $d->penyesuaianTeks();
            $baris .= "\n  Harga: " . rupiah($d->harga_satuan) . ' x ' . $d->jumlah . ($selisih ? ' ' . $selisih . ' (benefit)' : '') . ' = ' . rupiah($d->subtotal);
            // Perubahan benefit dari klien, agar owner melihatnya di pesan WhatsApp.
            if ($d->benefitDiubah()) {
                foreach ($d->benefitDitambah() as $poin) $baris .= "\n  Tambah benefit: " . $poin;
                foreach ($d->benefitDihapus() as $poin) $baris .= "\n  Tanpa benefit: " . $poin;
                $baris .= "\n  Benefit final: " . (implode('; ', $d->benefitFinal()) ?: '(dikosongkan)');
            }
            if ($d->perluPenawaran()) $baris .= "\n  (Harga menunggu penyesuaian admin)";
            return $baris;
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
        // Harga belum final = DP belum bisa dinilai cukup. Dibaca dari database, bukan relasi yang mungkin usang.
        if ($this->status_pemesanan === 'Menunggu Konfirmasi' && $b > 0 && $b >= $this->dpTarget()
            && ! $this->detail()->menungguPenawaran()->exists()) {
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
            . ($this->menungguHarga() ? ' (belum final, menunggu penetapan harga admin)' : '')
            // Catatan umum hanya ada di pesanan lama; pesanan baru memakai custom request per layanan (di daftar layanan).
            . ($this->catatan ? "\n*Catatan*: {$this->catatan}" : '')
            . "\n\nMohon informasinya. Terima kasih 🙏";
        return wa_admin_url($msg);
    }
}
