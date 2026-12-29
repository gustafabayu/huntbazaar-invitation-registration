<?php

namespace Tests\Feature;

use App\Mail\ThankYouEmail;
use Tests\TestCase;

class ThankYouEmailContentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'huntbazaar.event.name' => 'HUNTBAZAAR',
            'huntbazaar.event.date' => '2026-12-12',
            'huntbazaar.event.timezone' => 'Asia/Jakarta',
        ]);
    }

    public function test_email_contains_greeting_thanks_event_date_and_registration_code(): void
    {
        $body = (new ThankYouEmail('Siti Rahma', 'HBZ-26-ABC123'))->render();

        $this->assertStringContainsString('Siti Rahma', $body);
        $this->assertStringContainsString('Thank you for registering for HUNTBAZAAR', $body);
        $this->assertStringContainsString('HBZ-26-ABC123', $body);
        $this->assertStringContainsString('2026-12-12', $body);
    }

    public function test_email_is_plain_text_without_html(): void
    {
        $mailable = new ThankYouEmail('Siti Rahma', 'HBZ-26-ABC123');

        $this->assertSame('mail.thank-you', $mailable->content()->text);
        $this->assertNull($mailable->content()->html);
        $this->assertStringNotContainsString('<html', $mailable->render());
        $this->assertStringNotContainsString('<div', $mailable->render());
    }

    public function test_email_content_follows_event_config(): void
    {
        config([
            'huntbazaar.event.name' => 'HUNTBAZAAR Special',
            'huntbazaar.event.date' => '2027-01-05',
        ]);

        $mailable = new ThankYouEmail('Siti Rahma', 'HBZ-26-ABC123');
        $body = $mailable->render();

        $this->assertStringContainsString('Thank you for registering for HUNTBAZAAR Special', $body);
        $this->assertStringContainsString('2027-01-05', $body);
        $this->assertStringContainsString('HUNTBAZAAR Special', $mailable->envelope()->subject);
        $this->assertStringNotContainsString('2026-12-12', $body);
    }

    public function test_event_date_line_is_omitted_when_date_not_configured(): void
    {
        config(['huntbazaar.event.date' => null]);

        $body = (new ThankYouEmail('Siti Rahma', 'HBZ-26-ABC123'))->render();

        $this->assertStringNotContainsString('Event date:', $body);
        $this->assertStringContainsString('Thank you for registering for HUNTBAZAAR', $body);
        $this->assertStringContainsString('HBZ-26-ABC123', $body);
    }
}
