<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

class FailOnceInvitationTransport extends AbstractTransport
{
    /** @var list<string> */
    public array $messages = [];

    private int $attempts = 0;

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        $this->messages[] = $original instanceof Email ? (string) $original->getTextBody() : '';

        if ($this->attempts === 0) {
            $this->attempts++;
            throw new TransportException('Transient test transport failure.');
        }

        $this->attempts++;
    }

    public function __toString(): string
    {
        return 'fail-once-invitation-transport://test';
    }
}
