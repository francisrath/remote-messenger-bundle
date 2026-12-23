<?php

declare(strict_types=1);

namespace RemoteMessenger\Message;

enum MessageState: string
{
    /** Waits for the client, for the first time or after a reject with a retry */
    case Queued = 'queued';
    /** The client fetched it and hasn't answered yet */
    case Delivered = 'delivered';
    /** The client acknowledged it */
    case Acknowledged = 'acknowledged';
    /** The client rejected it for good */
    case Rejected = 'rejected';
    /** Delivered max_attempts times without an answer */
    case Failed = 'failed';
    /** Its lifetime ended, or its client was deleted, before the client answered */
    case Expired = 'expired';

    public function isFinished(): bool
    {
        return self::Queued !== $this && self::Delivered !== $this;
    }
}
