<?php

declare(strict_types=1);

namespace RemoteMessenger\Event;

use RemoteMessenger\Entity\RemoteClientInterface;

final class ClientRegisteredEvent
{
    public function __construct(public readonly RemoteClientInterface $client)
    {
    }
}
