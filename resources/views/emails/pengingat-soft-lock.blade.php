<!DOCTYPE html>
<html lang="id">
<body style="margin:0;padding:24px;background:#FDFBF7;font-family:Arial,Helvetica,sans-serif;color:#222222;">
    <div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #D4AF37;border-radius:12px;overflow:hidden;">
        <div style="background:#4A0E17;padding:20px 24px;">
            <p style="margin:0;font-size:20px;color:#D4AF37;font-family:Georgia,serif;">Ike's Gallery</p>
            <p style="margin:4px 0 0;font-size:11px;letter-spacing:2px;color:#ffffff;text-transform:uppercase;">Wedding &amp; Catering</p>
        </div>
        <div style="padding:24px;font-size:14px;line-height:1.6;">
            <p style="margin:0 0 12px;">Halo {{ $p->pelanggan?->nama ?? 'Pelanggan' }},</p>
            <p style="margin:0 0 12px;">Slot tanggal acara untuk pesanan <strong>{{ $p->kode }}</strong> ({{ tgl_long($p->tanggal_acara) }}) sedang kami tahan sampai
                <strong>{{ $batas }}</strong>.</p>
            <p style="margin:0 0 20px;">Mohon kirim bukti pembayaran DP sebelum batas tersebut agar pesanan tidak dibatalkan otomatis dan tanggal acara tetap aman untuk Anda.</p>
            <p style="margin:0 0 20px;"><a href="{{ $url }}" style="display:inline-block;background:#D4AF37;color:#33090F;font-weight:bold;text-decoration:none;padding:10px 22px;border-radius:999px;">Lihat Status Pesanan</a></p>
            <p style="margin:0;font-size:12px;color:#777777;">Bila Anda sudah membayar, abaikan pesan ini atau hubungi kami lewat WhatsApp.</p>
        </div>
    </div>
</body>
</html>
