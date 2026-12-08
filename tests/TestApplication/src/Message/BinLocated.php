<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\TestApplication\Message;

use RemoteMessenger\Attribute\AsRemoteMessage;

#[AsRemoteMessage('bin_located', inbound: true)]
final class BinLocated
{
    public function __construct(public readonly int $binId, public readonly bool $found)
    {
    }
}
