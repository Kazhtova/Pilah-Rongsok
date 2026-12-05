<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public $otpCode;

    /**
     * Menerima kode OTP dari AuthController.
     */
    public function __construct($otpCode)
    {
        $this->otpCode = $otpCode;
    }

    /**
     * Mengatur subjek dan pengirim email.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Kode OTP PilahRongsok Anda',
        );
    }

    /**
     * Menghubungkan ke template Blade.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.otp', // Mengarah ke resources/views/emails/otp.blade.php
        );
    }

    public function attachments(): array
    {
        return [];
    }
}