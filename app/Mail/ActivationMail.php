<?php

namespace App\Mail;

use App\Services\Auth\OtpCodes;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The activation code, or, without one, the advice to use WhatsApp instead. */
class ActivationMail extends Mailable
{
    public function __construct(public ?string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Aktivasi akun Mr. Twin');
    }

    public function content(): Content
    {
        $text = $this->code
            ? "<p>Kode aktivasi Anda: <strong style=\"font-size:20px\">{$this->code}</strong></p><p>Berlaku ".OtpCodes::TTL_MINUTES.' menit. Jangan berikan kode ini kepada siapa pun.</p>'
            : '<p>Akun Anda punya nomor HP terdaftar. Aktifkan dengan memasukkan nomor tersebut; kodenya dikirim lewat WhatsApp.</p>';

        return new Content(htmlString: $text.'<p>Abaikan email ini kalau Anda tidak memintanya.</p>');
    }
}
