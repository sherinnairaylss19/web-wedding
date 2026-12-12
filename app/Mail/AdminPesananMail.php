<?php

namespace App\Mail;

use App\Models\{PengajuanReschedule, Pemesanan};
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Email untuk admin: pesanan baru dari klien, atau pengajuan reschedule bila $pengajuan diisi.
 * Dikirim oleh App\Services\EmailAdminService.
 */
class AdminPesananMail extends Mailable
{
    public function __construct(public Pemesanan $pemesanan, public ?PengajuanReschedule $pengajuan = null) {}

    public function envelope(): Envelope
    {
        $judul = $this->pengajuan ? 'Pengajuan reschedule' : 'Pesanan baru';

        return new Envelope(subject: "{$judul} {$this->pemesanan->kode} – Ike's Gallery");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-pesanan', with: [
            'p' => $this->pemesanan,
            'r' => $this->pengajuan,
            'url' => route('admin.pemesanan.show', ['pemesanan' => $this->pemesanan->kode]),
        ]);
    }
}
