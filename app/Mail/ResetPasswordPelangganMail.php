<?php

namespace App\Mail;

use App\Models\Pelanggan;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tautan atur ulang password akun pelanggan (broker 'pelanggans'; dikirim lewat Pelanggan::sendPasswordResetNotification). */
class ResetPasswordPelangganMail extends Mailable
{
    public function __construct(public Pelanggan $pelanggan, public string $tautan, public int $menit) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Atur ulang password akun Ike's Gallery");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.pelanggan-reset-password', with: [
            'nama' => $this->pelanggan->nama,
            'tautan' => $this->tautan,
            'menit' => $this->menit,
        ]);
    }
}
