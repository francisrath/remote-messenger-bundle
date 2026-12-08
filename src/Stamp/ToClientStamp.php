<?php

declare(strict_types=1);

namespace RemoteMessenger\Stamp;

use RemoteMessenger\Entity\RemoteClientInterface;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Addresses a message to one remote client. Messages without it are refused by the remote-messenger transport.
 *
 * Pass the client, or its UUID if that is unambiguous (only one user registered a client with it).
 */
final class ToClientStamp implements StampInterface
{
    public readonly string $clientUuid;
    /** Identifies the client when a client was passed (see RemoteClientInterface::getQueueName()) */
    public readonly ?string $queueName;

    public function __construct(RemoteClientInterface|string $client)
    {
        if ($client instanceof RemoteClientInterface) {
            $this->clientUuid = $client->getUuid();
            $this->queueName = $client->getQueueName();
        } else {
            $this->clientUuid = strtolower($client);
            $this->queueName = null;
        }
    }
}
