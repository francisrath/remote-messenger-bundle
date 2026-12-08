<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\TestApplication\Message;

use RemoteMessenger\Attribute\AsRemoteMessage;

#[AsRemoteMessage('weigh_lot')]
final class WeighLot
{
    public function __construct(public readonly int $lotId)
    {
    }
}
