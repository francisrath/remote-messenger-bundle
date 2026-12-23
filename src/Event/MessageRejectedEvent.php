<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

use RemoteMessenger\Entity\RemoteClientInterface;
use RemoteMessenger\Entity\RemoteMessage;

/**
 * The client rejected the message; RemoteMessage::getReason() is its reason.
 */
final class MessageRejectedEvent extends AbstractMessageEvent
{
    public function __construct(
        RemoteClientInterface $client,
        RemoteMessage $message,
        /** Whether the message is delivered again, with the same id */
        public readonly bool $willRetry,
    ) {
        parent::__construct($client, $message);
    }
}
