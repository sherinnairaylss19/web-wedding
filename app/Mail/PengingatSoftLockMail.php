<?php

namespace App\Mail;

use App\Models\Pemesanan;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Email pengingat tenggat pembayaran DP (soft-lock) untuk pelanggan; dikirim oleh App\Services\PengingatSoftLockService bila diaktifkan. */
class PengingatSoftLockMail extends Mailable
{
    public function __construct(public Pemesanan $pemesanan) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Pengingat pembayaran DP pesanan {$this->pemesanan->kode} – Ike's Gallery");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.pengingat-soft-lock', with: [
            'p' => $this->pemesanan,
            'batas' => $this->pemesanan->soft_lock_sampai?->copy()->timezone('Asia/Jakarta')->translatedFormat('l, j F Y, H:i') . ' WIB',
            'url' => route('pemesanan.status', ['pemesanan' => $this->pemesanan->kode]),
        ]);
    }
}
