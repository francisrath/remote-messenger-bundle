<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\TestApplication\Message;

use RemoteMessenger\Attribute\AsRemoteMessage;

#[AsRemoteMessage('locate_bin')]
final class LocateBin
{
    public function __construct(public readonly int $binId, public readonly ?string $color = null)
    {
    }
}
