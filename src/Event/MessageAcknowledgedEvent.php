<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

/**
 * The client acknowledged the message; RemoteMessage::getResult() is what it sent as "result". It can follow
 * a MessageExpiredEvent or MessageFailedEvent if the client's answer was late.
 */
final class MessageAcknowledgedEvent extends AbstractMessageEvent
{
}
