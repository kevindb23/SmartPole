<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class VerifyEmailMail extends Mailable
{
    public function __construct(
        public User $user,
        public string $code,
        public string $link,
        public int $codeMinutes,
        public int $linkMinutes,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your '.config('app.name').' verification code: '.$this->code);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.verify-email', text: 'mail.verify-email-text');
    }
}
