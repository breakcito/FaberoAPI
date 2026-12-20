<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class GuiaFirmadaMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $datosGuia
     * @param  array<int, array{path: string, name?: string|null}>  $adjuntos
     */
    public function __construct(
        public array $datosGuia,
        public array $adjuntos = []
    ) {}

    public function envelope(): Envelope
    {
        $numero = $this->datosGuia['guia_remitente'] ?? $this->datosGuia['guia_transportista'] ?? '';
        $subject = trim('Guía Firmada '.($numero ? "— {$numero}" : '').' | Fabero');

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.guia-firmada',
            with: [
                'datosGuia' => $this->datosGuia,
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $resultado = [];
        foreach ($this->adjuntos as $adjunto) {
            $path = $adjunto['path'];
            if (! is_file($path)) {
                continue;
            }
            $item = Attachment::fromPath($path);
            if (! empty($adjunto['name'])) {
                $item = $item->as($adjunto['name']);
            }
            $resultado[] = $item;
        }

        return $resultado;
    }
}
