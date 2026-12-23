<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

/**
 * The message was delivered max_attempts times without an answer; it isn't delivered again.
 */
final class MessageFailedEvent extends AbstractMessageEvent
{
}
