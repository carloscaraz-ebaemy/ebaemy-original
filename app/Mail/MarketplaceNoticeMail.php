<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Correo genérico del marketplace: un título, párrafos y un botón.
 *
 * Lo usan los avisos que no tienen plantilla propia (recordatorio a la
 * tienda, «la tienda no respondió» al comprador, vencimiento, cambios de
 * estado). Los avisos con plantilla (nuevo pedido a la tienda, confirmación
 * al comprador) siguen con sus Mailables.
 */
class MarketplaceNoticeMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $subjectLine,
        public string $title,
        public array $lines,
        public ?string $ctaText = null,
        public ?string $ctaUrl = null,
        public ?string $footnote = null
    ) {}

    public function build()
    {
        $fromAddr = config('mail.from.address') ?: 'no-reply@ebaemy.com';

        return $this
            ->from($fromAddr, 'ebaemy Marketplace')
            ->replyTo('soporte@ebaemy.com', 'Soporte ebaemy')
            ->subject($this->subjectLine)
            ->view('emails.marketplace_notice', [
                'title'    => $this->title,
                'lines'    => $this->lines,
                'ctaText'  => $this->ctaText,
                'ctaUrl'   => $this->ctaUrl,
                'footnote' => $this->footnote,
            ]);
    }
}
