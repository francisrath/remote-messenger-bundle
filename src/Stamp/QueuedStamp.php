<?php

declare(strict_types=1);

namespace RemoteMessenger\Stamp;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Added by the remote-messenger transport when it queues a message.
 *
 * @internal
 */
final class QueuedStamp implements StampInterface
{
    public function __construct(
        public readonly string $transportName,
        public readonly \DateTimeImmutable $queuedAt,
        public readonly ?\DateTimeImmutable $expiresAt,
    ) {
    }
}
