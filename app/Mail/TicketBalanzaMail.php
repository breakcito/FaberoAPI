<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class TicketBalanzaMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $datosTicket
     */
    public function __construct(
        public array $datosTicket,
        public ?string $pdfPath = null,
        public ?string $pdfName = null
    ) {}

    public function envelope(): Envelope
    {
        $ticket = $this->datosTicket['ticket'] ?? '';
        $subject = trim('Ticket de Balanza '.($ticket ? "— {$ticket}" : '').' | Fabero');

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ticket-balanza',
            with: [
                'datosTicket' => $this->datosTicket,
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        if (! $this->pdfPath || ! is_file($this->pdfPath)) {
            return [];
        }

        $attachment = Attachment::fromPath($this->pdfPath);
        if (! empty($this->pdfName)) {
            $attachment = $attachment->as($this->pdfName);
        }

        return [$attachment];
    }
}
