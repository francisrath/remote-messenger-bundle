<?php

declare(strict_types=1);

namespace RemoteMessenger\Stamp;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * The message expires this many seconds after it was queued: it is never delivered after that.
 */
final class ExpiresAfterStamp implements StampInterface
{
    public function __construct(public readonly int $seconds)
    {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('A message must live for at least one second.');
        }
    }
}
