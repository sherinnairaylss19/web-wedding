<!DOCTYPE html>
<html lang="id">
<body style="margin:0;padding:24px;background:#FDFBF7;font-family:Arial,Helvetica,sans-serif;color:#222222;">
    <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #D4AF37;border-radius:12px;overflow:hidden;">
        <div style="background:#800020;padding:20px 24px;">
            <p style="margin:0;font-size:20px;color:#D4AF37;font-family:Georgia,serif;">Ike's Gallery</p>
            <p style="margin:4px 0 0;font-size:11px;letter-spacing:2px;color:#ffffff;text-transform:uppercase;">Wedding &amp; Catering</p>
        </div>
        <div style="padding:24px;font-size:14px;line-height:1.6;">
            <p style="margin:0 0 16px;font-size:16px;font-weight:bold;color:#800020;">
                {{ $r ? 'Klien mengajukan perubahan jadwal' : 'Ada pemesanan baru' }}
            </p>

            <p style="margin:0 0 12px;">
                <strong>Kode pesanan:</strong> {{ $p->kode }}<br>
                <strong>Nama klien:</strong> {{ $p->klien?->nama ?? '-' }}<br>
                <strong>WhatsApp klien:</strong>
                @if ($p->klien && wa_url($p->klien->no_hp))
                    <a href="{{ wa_url($p->klien->no_hp) }}" style="color:#800020;">{{ $p->klien->no_hp }}</a>
                @else
                    -
                @endif
            </p>

            <p style="margin:0 0 4px;"><strong>Paket:</strong></p>
            <ul style="margin:0 0 12px;padding-left:20px;">
                @foreach ($p->detail as $d)
                    <li>
                        {{ $d->layanan?->nama ?? 'Layanan dihapus' }} x{{ $d->jumlah }}
                        <br><span style="color:#777777;">{{ rupiah($d->harga_satuan) }} x {{ $d->jumlah }}{{ $d->penyesuaian ? ' ' . $d->penyesuaianTeks() . ' (benefit)' : '' }} = {{ rupiah($d->subtotal) }}</span>
                        @if ($d->benefitDiubah())
                            @foreach ($d->benefitDitambah() as $poin)<br><span style="color:#800020;">Tambah benefit: {{ $poin }}</span>@endforeach
                            @foreach ($d->benefitDihapus() as $poin)<br><span style="color:#800020;">Tanpa benefit: {{ $poin }}</span>@endforeach
                            <br>Benefit final: {{ implode('; ', $d->benefitFinal()) ?: '(dikosongkan)' }}
                        @endif
                        @if ($d->perluPenawaran())<br><strong style="color:#800020;">Perlu penawaran</strong>@endif
                        @if ($d->custom_request)
                            <br><span style="color:#777777;">Permintaan khusus: {{ $d->custom_request }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>

            @if ($r)
                <p style="margin:0 0 12px;">
                    <strong>Tanggal saat ini:</strong> {{ tgl_long($r->tanggal_lama) }}<br>
                    <strong>Tanggal diminta:</strong> {{ tgl_long($r->tanggal_baru) }}<br>
                    <strong>Alasan:</strong> {{ $r->alasan }}
                </p>
                <p style="margin:0 0 20px;font-size:12px;color:#777777;">Tanggal acara belum berubah sampai Anda menyetujui pengajuan ini.</p>
            @else
                <p style="margin:0 0 20px;">
                    <strong>Tanggal acara:</strong> {{ tgl_long($p->tanggal_acara) }}<br>
                    <strong>Lokasi:</strong> {{ $p->lokasi_acara }}<br>
                    @if ($p->lokasi_detail)
                        <strong>Patokan:</strong> {{ $p->lokasi_detail }}<br>
                    @endif
                    <strong>Estimasi biaya:</strong> {{ rupiah($p->total_biaya) }}
                </p>
            @endif

            <p style="margin:0;"><a href="{{ $url }}" style="display:inline-block;background:#D4AF37;color:#33090F;font-weight:bold;text-decoration:none;padding:10px 22px;border-radius:999px;">Buka Detail Pesanan</a></p>
        </div>
    </div>
</body>
</html>
