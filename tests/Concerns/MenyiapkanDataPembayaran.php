<?php

namespace Tests\Concerns;

use App\Models\{Klien, Layanan, Pelanggan, Pemesanan, TransaksiPembayaran};
use App\Services\Gateway\FakeGateway;

/**
 * Pembantu data uji untuk tes gateway pembayaran (webhook dan VirtualAccountDinamisService): pesanan, pembayaran tunai, pesanan
 * "perlu penawaran", dan tagihan VA yang sudah diterbitkan FakeGateway. Total biaya uji Rp 10.000.000 (DP 50% = Rp 5.000.000).
 * Dipakai di kelas tes yang juga memakai RefreshDatabase.
 */
trait MenyiapkanDataPembayaran
{
    private int $urutAkun = 0;
    private int $urutPesanan = 0;
    private int $urutTagihan = 0;

    private function siapkanKonfigurasiGateway(): void
    {
        config([
            'ikes.fonnte_token' => null, 'ikes.dp_persen' => 50,
            'ikes.pemesanan.soft_lock_jam' => 24, 'ikes.notifikasi.email_pengingat' => false,
            'pembayaran.gateway.driver' => 'fake', 'pembayaran.gateway.fake.secret' => 'rahasia-tes-lokal',
            'pembayaran.gateway.webhook_per_menit' => 120,
        ]);
    }

    private function buatPesanan(array $o = []): Pemesanan
    {
        $this->urutAkun++;
        $this->urutPesanan++;
        $pel = Pelanggan::create([
            'nama' => 'Rina ' . $this->urutAkun, 'email' => "rina{$this->urutAkun}@ikes.test",
            'no_hp' => '0812-3456-7890', 'password' => bcrypt('rahasia123'),
        ]);
        $k = Klien::create(['nama' => 'Ayu Pratiwi', 'no_hp' => '0812-3456-' . str_pad((string) $this->urutPesanan, 4, '0', STR_PAD_LEFT)]);

        return Pemesanan::create(array_merge([
            'kode' => sprintf('IKG-2026-%03d', $this->urutPesanan), 'klien_id' => $k->id, 'pelanggan_id' => $pel->id,
            'tanggal_acara' => now('Asia/Jakarta')->addDays(45)->toDateString(), 'lokasi_acara' => 'Gedung Uji',
            'total_biaya' => 10_000_000, 'status_pemesanan' => 'Menunggu Konfirmasi',
        ], $o));
    }

    private function catatTunai(Pemesanan $p, int $nominal): void
    {
        $p->pembayaran()->create(['jenis_pembayaran' => 'DP', 'metode_bayar' => 'Tunai', 'nominal' => $nominal, 'tanggal_bayar' => today()->toDateString()]);
        $p->refreshPembayaran();
    }

    /** Satu baris layanan sebesar total pesanan, agar ubahRincian admin punya baris untuk diubah. */
    private function tambahBarisLayanan(Pemesanan $p, bool $perluPenawaran = false): \App\Models\DetailPemesanan
    {
        $l = Layanan::create(['nama' => 'Wedding Uji ' . $p->id, 'kategori' => 'Wedding', 'deskripsi' => 'Paket uji', 'harga' => (int) $p->total_biaya]);

        return $p->detail()->create([
            'layanan_id' => $l->id, 'jumlah' => 1, 'harga_satuan' => (int) $p->total_biaya, 'subtotal' => (int) $p->total_biaya,
            'rincian_harga' => $perluPenawaran ? ['perlu_penawaran' => true] : null,
        ]);
    }

    private function menungguHarga(Pemesanan $p): void
    {
        $this->tambahBarisLayanan($p, perluPenawaran: true);
    }

    /** Tagihan VA yang sudah "diterbitkan" FakeGateway (nomor VA dan id transaksi terisi), tanpa melalui VirtualAccountDinamisService. */
    private function buatTagihan(Pemesanan $p, array $o = []): TransaksiPembayaran
    {
        $this->urutTagihan++;
        $t = TransaksiPembayaran::create(array_merge([
            'pemesanan_id' => $p->id, 'jenis' => 'DP', 'nominal' => 5_000_000, 'bank' => 'BCA', 'gateway' => 'fake',
            'order_id' => "{$p->kode}-DP-T{$this->urutTagihan}", 'status' => TransaksiPembayaran::MENUNGGU,
            'kedaluwarsa_pada' => now()->addHours(24),
        ], $o));
        $va = (new FakeGateway())->buatVa($t);
        $t->update(['nomor_va' => $va->nomorVa, 'id_transaksi_gateway' => $va->idTransaksiGateway]);

        return $t->refresh();
    }
}
