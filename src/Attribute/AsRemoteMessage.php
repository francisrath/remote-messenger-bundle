<?php

declare(strict_types=1);

namespace RemoteMessenger\Attribute;

/**
 * Gives a message class the stable wire name ("type") that clients see instead of the PHP class name.
 *
 * Messages are sent to clients by default; with inbound: true clients may also send it to the application.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class AsRemoteMessage
{
    public function __construct(
        public readonly string $type,
        public readonly bool $inbound = false,
    ) {
    }
}
