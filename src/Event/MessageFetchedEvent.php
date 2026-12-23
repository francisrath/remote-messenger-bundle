<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

/**
 * A client received the message; dispatched again when it is delivered again (see RemoteMessage::getAttempts()).
 */
final class MessageFetchedEvent extends AbstractMessageEvent
{
}
