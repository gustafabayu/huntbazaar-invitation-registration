<?php

namespace App\Mail;

use App\Support\EventConfiguration;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ThankYouEmail extends Mailable
{
    public function __construct(
        private readonly string $fullName,
        private readonly string $registrationCode,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Thank you for registering — '.config('huntbazaar.event.name', 'HUNTBAZAAR'),
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'mail.thank-you',
            with: [
                'fullName' => $this->fullName,
                'eventName' => config('huntbazaar.event.name', 'HUNTBAZAAR'),
                'eventDate' => EventConfiguration::isoDate(),
                'registrationCode' => $this->registrationCode,
            ],
        );
    }
}
