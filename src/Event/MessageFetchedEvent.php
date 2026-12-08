<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

use RemoteMessenger\Entity\RemoteClientInterface;
use Symfony\Component\Messenger\Envelope;

/**
 * A client received the message; dispatched again when it is delivered again.
 */
final class MessageFetchedEvent extends AbstractMessageEvent
{
    public function __construct(RemoteClientInterface $client, Envelope $envelope, public readonly int $attempt)
    {
        parent::__construct($client, $envelope);
    }
}
