<?php

namespace App\Modules\Notifications\Mail;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Shared behaviour for the two authentication emails.
 *
 * Mailables never implement ShouldQueue: the queued job calls sendNow() so
 * that expiry checking, retries, and failure sanitisation stay in one place.
 */
abstract class AuthenticationMail extends Mailable
{
    public function __construct(
        protected readonly string $actionUrl,
        protected readonly DateTimeImmutable $expiresAt,
    ) {}

    abstract protected function subjectLine(): string;

    abstract protected function htmlView(): string;

    abstract protected function textView(): string;

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine(),
            from: new Address(
                (string) config('mail.from.address'),
                (string) config('mail.from.name'),
            ),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: $this->htmlView(),
            text: $this->textView(),
            with: $this->sharedViewData(),
        );
    }

    /**
     * @return array{actionUrl: string, expiresAt: string, expiryStatement: string}
     */
    protected function sharedViewData(): array
    {
        $formatted = $this->expiresAt
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i \U\T\C');

        return [
            'actionUrl' => $this->actionUrl,
            'expiresAt' => $formatted,
            'expiryStatement' => 'This link expires on '.$formatted.'.',
        ];
    }
}
