<?php

namespace App\Mail;

use App\Models\EmailTemplate;
use App\Support\Branding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * An email built from an {@see EmailTemplate}, already rendered to HTML.
 */
class TemplatedMessage extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, string>  $pdfs  PDF files to attach, as file name => content.
     */
    public function __construct(
        public string $subjectLine,
        public string $bodyHtml,
        public array $pdfs = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return array_map(
            fn (string $name): Attachment => Attachment::fromData(fn (): string => $this->pdfs[$name], $name)->withMime('application/pdf'),
            array_keys($this->pdfs),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.template',
            with: [
                'body' => $this->bodyHtml,
                'companyName' => setting('company.name'),
                'accent' => setting('branding.accent'),
                'showPoweredBy' => Branding::showPoweredBy(),
            ],
        );
    }
}
