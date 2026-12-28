<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class RevisionCuentasMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array $nuevos solo lo que no estaba en la revisión anterior */
    public function __construct(public array $nuevos, public int $total) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Revisión de cuentas: ' . count($this->nuevos) . ' por revisar');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.revision-cuentas', with: ['panel' => config('app.frontend_url') . '/superadmin/revision']);
    }
}
