<?php

namespace App\Mail;

use App\Models\Pelanggan;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tautan verifikasi email akun pelanggan baru (dikirim oleh App\Services\EmailAkunPelangganService). */
class VerifikasiEmailPelangganMail extends Mailable
{
    public function __construct(public Pelanggan $pelanggan, public string $tautan, public int $menit) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Verifikasi email akun Ike's Gallery");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.pelanggan-verifikasi', with: [
            'nama' => $this->pelanggan->nama,
            'tautan' => $this->tautan,
            'menit' => $this->menit,
        ]);
    }
}
