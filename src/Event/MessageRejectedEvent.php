<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

use RemoteMessenger\Entity\RemoteClientInterface;
use Symfony\Component\Messenger\Envelope;

final class MessageRejectedEvent extends AbstractMessageEvent
{
    public function __construct(
        RemoteClientInterface $client,
        Envelope $envelope,
        public readonly ?string $reason,
        public readonly bool $willRetry,
    ) {
        parent::__construct($client, $envelope);
    }
}
