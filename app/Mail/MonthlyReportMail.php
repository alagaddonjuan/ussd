<?php

namespace App\Mail;

use App\Models\Client;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class MonthlyReportMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $summary
     */
    public function __construct(
        public Client $client,
        public string $periodLabel,
        public array $summary,
        public string $xlsxPath,
        public string $attachmentFilename
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "{$this->periodLabel} USSD Usage & Cost Report — {$this->client->name}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.monthly-report',
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        if (! is_file($this->xlsxPath)) {
            return [];
        }

        return [
            Attachment::fromPath($this->xlsxPath)
                ->as($this->attachmentFilename)
                ->withMime('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
        ];
    }
}
