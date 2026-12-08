<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

use RemoteMessenger\Entity\RemoteClientInterface;
use Symfony\Component\Messenger\Envelope;

final class MessageAcknowledgedEvent extends AbstractMessageEvent
{
    /**
     * @param array<mixed>|null $result what the client sent as "result"
     */
    public function __construct(RemoteClientInterface $client, Envelope $envelope, public readonly ?array $result)
    {
        parent::__construct($client, $envelope);
    }
}
