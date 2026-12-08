<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

/**
 * The application queued the message for the client; getMessageId() is the id the client will see.
 */
final class MessageQueuedEvent extends AbstractMessageEvent
{
}
