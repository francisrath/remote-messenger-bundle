<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

/**
 * The message expired or its client was deleted before it was acknowledged; it is never delivered again.
 */
final class MessageExpiredEvent extends AbstractMessageEvent
{
}
