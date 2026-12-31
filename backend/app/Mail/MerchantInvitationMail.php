<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class MerchantInvitationMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly string $merchantName,
        public readonly string $merchantPublicId,
        public readonly string $invitationPublicId,
        public readonly string $token,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Invitation to '.$this->merchantName,
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.dashboard.merchant-invitation',
            with: [
                'merchantName' => $this->merchantName,
                'merchantPublicId' => $this->merchantPublicId,
                'invitationPublicId' => $this->invitationPublicId,
                'token' => $this->token,
            ],
        );
    }
}
