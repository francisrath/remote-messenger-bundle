<?php

declare(strict_types=1);

namespace RemoteMessenger\Stamp;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Marks a message a remote client sent to the application. Handlers get it as their second argument;
 * RemoteClientManagerInterface::findByQueueName($stamp->queueName) loads the client.
 */
final class FromClientStamp implements StampInterface
{
    public function __construct(
        public readonly string $clientUuid,
        public readonly string $queueName,
    ) {
    }
}
