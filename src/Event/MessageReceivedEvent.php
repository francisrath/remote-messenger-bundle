<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

use RemoteMessenger\Entity\RemoteClientInterface;
use Symfony\Component\Messenger\Envelope;

/**
 * A client sent the message to the application, and it was dispatched on the bus (the envelope dispatch()
 * returned, with a FromClientStamp). Not dispatched for a request the client repeated.
 */
final class MessageReceivedEvent
{
    public function __construct(
        public readonly RemoteClientInterface $client,
        public readonly Envelope $envelope,
    ) {
    }
}
