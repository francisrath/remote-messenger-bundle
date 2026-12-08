<?php

declare(strict_types=1);

namespace RemoteMessenger\Stamp;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * The id of the message this one answers. On a message from a client it is the id of the application's
 * message (the client's "in_reply_to"); on a message to a client it is sent as "reply_to".
 */
final class ReplyToStamp implements StampInterface
{
    public function __construct(public readonly string $messageId)
    {
    }
}
