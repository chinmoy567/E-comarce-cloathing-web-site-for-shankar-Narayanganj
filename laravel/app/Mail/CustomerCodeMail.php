<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A one-time code or confirmation link for a customer (spec 08). Sent synchronously. */
final class CustomerCodeMail extends Mailable
{
    public function __construct(
        public readonly string $heading,
        public readonly string $line,
        public readonly ?string $code = null,
        public readonly ?string $link = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->heading.' - '.config('site.name'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.customer-code');
    }
}
