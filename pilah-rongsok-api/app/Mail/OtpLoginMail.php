<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OtpLoginMail extends Mailable
{
    use Queueable, SerializesModels;

    public $otpCode;

    public function __construct($otpCode)
    {
        $this->otpCode = $otpCode;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Kode OTP Login Pilah Rongsok',
        );
    }

    public function content(): Content
    {
        // Kita menggunakan raw/html sederhana agar tidak perlu membuat file blade terpisah
        return new Content(
            htmlString: "<h1>Kode OTP Anda: <b>{$this->otpCode}</b></h1><p>Kode ini berlaku selama 5 menit. Jangan berikan kode ini kepada siapapun.</p>"
        );
    }
}