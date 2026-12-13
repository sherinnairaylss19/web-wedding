<?php

namespace App\Services;

use App\Models\{Admin, KonfirmasiPembayaran, Pelanggan, Pemesanan, RiwayatPembayaran};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Alur konfirmasi pembayaran (bukti transfer dari pelanggan -> verifikasi admin).
 *
 *  - kirim()  : pelanggan mengajukan konfirmasi untuk pesanannya. Belum dihitung sebagai pembayaran.
 *  - terima() : admin menerima -> baris Pembayaran dibuat (metode Transfer + kanal), status DP/Lunas dihitung ulang
 *               lewat Pemesanan::refreshPembayaran(), dan jejak audit riwayat_pembayaran ditulis.
 *  - tolak()  : admin menolak dengan alasan; tidak ada pembayaran yang dibuat.
 *
 * Semua aturan bisnis ada di sini, dan setiap metode memakai kunci baris (lockForUpdate) di dalam transaksi agar dua
 * permintaan bersamaan (kirim ganda, terima ganda, terima + tolak bersamaan) tidak sama-sama lolos.
 *
 * Aturan pengajuan pelanggan:
 *  - pesanan tidak Dibatalkan dan masih punya sisa tagihan;
 *  - hanya satu konfirmasi berstatus Menunggu per pesanan (mencegah kiriman ganda/spam);
 *  - nominal tidak melebihi sisa tagihan;
 *  - DP: hanya selama DP kebijakan belum terpenuhi, nominal minimal sebesar kekurangan DP;
 *  - Pelunasan: nominal harus sama dengan sisa tagihan.
 */
class KonfirmasiPembayaranService
{
    public const DISK = 'local';          // disk privat: bukti tidak punya URL publik
    public const FOLDER = 'bukti-konfirmasi';

    /**
     * Simpan pengajuan konfirmasi dari pelanggan. Kepemilikan pesanan dicek ulang di sini (setelah baris dikunci),
     * jadi service ini aman dipanggil dari mana pun.
     *
     * @param  array{jenis_pembayaran: string, kanal: string, nominal: int|string, tanggal_bayar: string, referensi?: ?string, catatan?: ?string}  $d
     */
    public function kirim(Pemesanan $pemesanan, Pelanggan $pelanggan, array $d, ?UploadedFile $bukti = null): KonfirmasiPembayaran
    {
        $path = null;

        try {
            return DB::transaction(function () use ($pemesanan, $pelanggan, $d, $bukti, &$path) {
                $p = Pemesanan::whereKey($pemesanan->id)->lockForUpdate()->firstOrFail();
                abort_unless($p->milikPelanggan($pelanggan->id), 403);

                $this->periksaPengajuan($p, $d);

                $path = $bukti?->store(self::FOLDER, self::DISK);

                return $p->konfirmasiPembayaran()->create([
                    'pelanggan_id' => $pelanggan->id,
                    'jenis_pembayaran' => $d['jenis_pembayaran'],
                    'kanal' => $d['kanal'],
                    'nominal' => (int) $d['nominal'],
                    'tanggal_bayar' => $d['tanggal_bayar'],
                    'bukti_transfer' => $path,
                    'referensi' => filled($d['referensi'] ?? null) ? trim($d['referensi']) : null,
                    'catatan' => filled($d['catatan'] ?? null) ? trim($d['catatan']) : null,
                    'status' => KonfirmasiPembayaran::MENUNGGU,
                ]);
            });
        } catch (Throwable $e) {
            // Transaksi gagal setelah file tersimpan: jangan tinggalkan file yatim.
            if ($path) {
                Storage::disk(self::DISK)->delete($path);
            }
            throw $e;
        }
    }

    /** Aturan bisnis pengajuan. Panggil dengan baris pesanan yang sudah dikunci. Melempar ValidationException. */
    public function periksaPengajuan(Pemesanan $p, array $d): void
    {
        if ($p->status_pemesanan === 'Dibatalkan') {
            throw $this->galat('konfirmasi', 'Pesanan ini sudah dibatalkan sehingga tidak dapat menerima pembayaran. Hubungi kami lewat WhatsApp bila ada pertanyaan.');
        }
        if ($p->menungguHarga()) {
            throw $this->galat('konfirmasi', Pemesanan::PESAN_MENUNGGU_HARGA);
        }

        $sisa = $p->sisa();
        if ($sisa <= 0) {
            throw $this->galat('konfirmasi', 'Pesanan ini sudah lunas, tidak ada tagihan yang perlu dikonfirmasi.');
        }

        if ($p->konfirmasiPembayaran()->menunggu()->exists()) {
            throw $this->galat('konfirmasi', 'Masih ada konfirmasi pembayaran yang menunggu verifikasi admin. Tunggu hingga diproses sebelum mengirim konfirmasi baru.');
        }

        $nominal = (int) $d['nominal'];
        if ($nominal > $sisa) {
            throw $this->galat('nominal', 'Nominal melebihi sisa tagihan (' . rupiah($sisa) . ').');
        }

        if ($d['jenis_pembayaran'] === 'DP') {
            $kurang = max(0, $p->dpTarget() - $p->terbayar());
            if ($kurang <= 0) {
                throw $this->galat('jenis_pembayaran', 'DP untuk pesanan ini sudah terpenuhi. Pilih jenis Pelunasan untuk membayar sisa tagihan.');
            }
            if ($nominal < $kurang) {
                throw $this->galat('nominal', 'Nominal DP minimal ' . rupiah($kurang) . ' (' . config('ikes.dp_persen') . '% dari total biaya).');
            }
        } elseif ($nominal !== $sisa) {
            throw $this->galat('nominal', 'Nominal pelunasan harus sama dengan sisa tagihan (' . rupiah($sisa) . ').');
        }
    }

    /**
     * Admin menerima konfirmasi: buat Pembayaran, hitung ulang status, tulis audit. Mengembalikan pesanan terbaru
     * (cek wasChanged('status_pemesanan') untuk tahu apakah pesanan otomatis dikonfirmasi).
     */
    public function terima(KonfirmasiPembayaran $konfirmasi, Admin $admin): Pemesanan
    {
        return DB::transaction(function () use ($konfirmasi, $admin) {
            $k = KonfirmasiPembayaran::whereKey($konfirmasi->id)->lockForUpdate()->firstOrFail();
            $this->pastikanMenunggu($k);

            $p = Pemesanan::whereKey($k->pemesanan_id)->lockForUpdate()->firstOrFail();
            if ($p->status_pemesanan === 'Dibatalkan') {
                throw $this->galat('konfirmasi', 'Pesanan sudah dibatalkan sehingga tidak dapat menerima pembayaran baru. Tolak konfirmasi ini.');
            }
            if ($p->menungguHarga()) {
                throw $this->galat('konfirmasi', 'Pesanan masih menunggu penetapan harga. Tetapkan harga lewat "Ubah Rincian" sebelum menerima pembayaran.');
            }

            // Sisa tagihan bisa sudah berubah sejak pelanggan mengirim (mis. admin mencatat tunai, atau rincian diubah).
            $sisa = $p->sisa();
            if ((int) $k->nominal > $sisa) {
                throw $this->galat('konfirmasi', 'Nominal konfirmasi (' . rupiah($k->nominal) . ') melebihi sisa tagihan saat ini (' . rupiah($sisa) . '). Tolak konfirmasi ini atau koreksi pembayaran lebih dulu.');
            }

            // Jenis yang diajukan pelanggan harus masih cocok dengan tagihan saat ini (admin mungkin sudah mencatat pembayaran
            // lain sejak konfirmasi dikirim): Pelunasan harus pas sebesar sisa, DP hanya selama DP kebijakan belum terpenuhi.
            if ($k->jenis_pembayaran === 'Pelunasan' && (int) $k->nominal !== $sisa) {
                throw $this->galat('konfirmasi', 'Nominal pelunasan pada konfirmasi (' . rupiah($k->nominal) . ') tidak sama dengan sisa tagihan saat ini (' . rupiah($sisa) . '). Tolak konfirmasi ini agar pelanggan dapat mengirim ulang, atau catat pembayarannya secara manual.');
            }
            if ($k->jenis_pembayaran === 'DP' && $p->dpTarget() - $p->terbayar() <= 0) {
                throw $this->galat('konfirmasi', 'DP pesanan ini sudah terpenuhi oleh pembayaran lain. Tolak konfirmasi ini agar pelanggan dapat mengirim konfirmasi pelunasan.');
            }

            $data = [
                'jenis_pembayaran' => $k->jenis_pembayaran,
                'metode_bayar' => 'Transfer',               // VA dan transfer manual sama-sama "Transfer" secara keuangan
                'kanal' => $k->kanal,
                'referensi' => $k->referensi,
                'nominal' => (int) $k->nominal,
                'tanggal_bayar' => $k->tanggal_bayar->toDateString(),
                'bukti_transaksi' => $k->bukti_transfer,    // file yang sama (disk privat), tidak disalin
                'catatan' => $k->catatan,
            ];
            $bayar = $p->pembayaran()->create($data + ['admin_id' => $admin->id]);
            $p->refreshPembayaran();

            RiwayatPembayaran::create([
                'pembayaran_id' => $bayar->id, 'pemesanan_id' => $p->id, 'admin_id' => $admin->id,
                'aksi' => RiwayatPembayaran::DICATAT, 'data_lama' => null, 'data_baru' => $data,
                'alasan' => "Diterima dari konfirmasi pelanggan #{$k->id}",
            ]);

            $k->update([
                'status' => KonfirmasiPembayaran::DITERIMA, 'alasan_tolak' => null,
                'diverifikasi_oleh' => $admin->id, 'diverifikasi_pada' => now(), 'pembayaran_id' => $bayar->id,
            ]);

            return $p;
        });
    }

    /** Admin menolak konfirmasi. Tidak ada pembayaran yang dibuat; pelanggan boleh mengirim konfirmasi baru. */
    public function tolak(KonfirmasiPembayaran $konfirmasi, Admin $admin, string $alasan): void
    {
        DB::transaction(function () use ($konfirmasi, $admin, $alasan) {
            $k = KonfirmasiPembayaran::whereKey($konfirmasi->id)->lockForUpdate()->firstOrFail();
            $this->pastikanMenunggu($k);

            $k->update([
                'status' => KonfirmasiPembayaran::DITOLAK, 'alasan_tolak' => $alasan,
                'diverifikasi_oleh' => $admin->id, 'diverifikasi_pada' => now(),
            ]);
        });
    }

    /** Hanya konfirmasi berstatus Menunggu yang bisa diproses; yang sudah diterima/ditolak tidak bisa diubah lagi. */
    private function pastikanMenunggu(KonfirmasiPembayaran $k): void
    {
        if ($k->status !== KonfirmasiPembayaran::MENUNGGU) {
            throw $this->galat('konfirmasi', 'Konfirmasi ini sudah diproses (' . $k->status . ') dan tidak dapat diubah lagi.');
        }
    }

    private function galat(string $kolom, string $pesan): ValidationException
    {
        return ValidationException::withMessages([$kolom => $pesan]);
    }
}
