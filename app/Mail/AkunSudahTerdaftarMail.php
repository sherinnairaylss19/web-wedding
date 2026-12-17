<?php

namespace App\Mail;

use App\Models\Pelanggan;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Dikirim ke pemilik email yang sudah punya akun saat seseorang (mungkin dirinya, mungkin orang lain) mendaftar lagi dengan
 * email itu. Layar pendaftaran tidak menampilkan galat "email sudah dipakai" (anti enumerasi); informasinya sampai lewat sini.
 */
class AkunSudahTerdaftarMail extends Mailable
{
    public function __construct(public Pelanggan $pelanggan) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Email Anda sudah terdaftar di Ike's Gallery");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.pelanggan-sudah-terdaftar', with: [
            'nama' => $this->pelanggan->nama,
            'terverifikasi' => $this->pelanggan->hasVerifiedEmail(),
            'urlLogin' => route('pelanggan.login'),
            'urlLupa' => route('pelanggan.password.request'),
            'urlVerifikasi' => route('pelanggan.verifikasi.notice'),
        ]);
    }
}
