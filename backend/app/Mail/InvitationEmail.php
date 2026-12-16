<?php

namespace App\Mail;

use App\Support\InvitationLink;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class InvitationEmail extends Mailable
{
    public function __construct(private readonly string $rawToken) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your invitation to '.config('huntbazaar.event.name', 'HUNTBAZAAR'),
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'mail.invitation',
            with: [
                'eventName' => config('huntbazaar.event.name', 'HUNTBAZAAR'),
                'eventDate' => config('huntbazaar.event.date'),
                'invitationUrl' => InvitationLink::for($this->rawToken),
            ],
        );
    }
}
