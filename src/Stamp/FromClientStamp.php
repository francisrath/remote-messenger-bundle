<?php

declare(strict_types=1);

namespace RemoteMessenger\Stamp;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Marks a message a remote client sent to the application. Handlers get it as their second argument;
 * RemoteClientManagerInterface::findByKey($stamp->clientKey) loads the client.
 */
final class FromClientStamp implements StampInterface
{
    public function __construct(
        public readonly string $clientUuid,
        /** See RemoteClientInterface::getKey() */
        public readonly string $clientKey,
        /** The id the client gave its message; put it in a ReplyToStamp to answer it */
        public readonly string $messageId,
    ) {
    }
}
