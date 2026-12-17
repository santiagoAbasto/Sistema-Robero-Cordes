<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * El pedido de precio a un proveedor: la lista de materiales en el cuerpo.
 *
 * Como la cotización al cliente, sale desde la casilla de la empresa y la
 * respuesta le llega a quien lo mandó.
 */
class PedidoAProveedor extends Mailable
{
    public function __construct(
        private Address $remitente,
        private ?Address $quienLoManda,
        private string $asunto,
        private string $cuerpo,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: $this->remitente,
            replyTo: $this->quienLoManda ? [$this->quienLoManda] : [],
            subject: $this->asunto,
        );
    }

    public function content(): Content
    {
        return new Content(htmlString: nl2br(e($this->cuerpo)));
    }
}
