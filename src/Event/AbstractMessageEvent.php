<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

use RemoteMessenger\Entity\RemoteClientInterface;
use RemoteMessenger\Entity\RemoteMessage;

/**
 * Dispatched in the transaction that changes the message: if a listener throws, the change is undone.
 */
abstract class AbstractMessageEvent
{
    public function __construct(
        public readonly RemoteClientInterface $client,
        /** The message after the change, with its id, type, body, state, result and reason */
        public readonly RemoteMessage $message,
    ) {
    }
}
