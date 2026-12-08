<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

use RemoteMessenger\Entity\RemoteClientInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

abstract class AbstractMessageEvent
{
    public function __construct(
        public readonly RemoteClientInterface $client,
        public readonly Envelope $envelope,
    ) {
    }

    /**
     * The id the client sees; the same as the TransportMessageIdStamp of the envelope dispatch() returned.
     */
    public function getMessageId(): string
    {
        $id = $this->envelope->last(TransportMessageIdStamp::class)?->getId();

        return \is_scalar($id) ? (string) $id : '';
    }

    public function getMessage(): object
    {
        return $this->envelope->getMessage();
    }
}
