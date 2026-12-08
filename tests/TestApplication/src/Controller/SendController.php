<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\TestApplication\Controller;

use RemoteMessenger\Stamp\ExpiresAfterStamp;
use RemoteMessenger\Stamp\ToClientStamp;
use RemoteMessenger\Tests\TestApplication\Message\LocateBin;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An application page that sends a message to a client.
 */
#[AsController]
final class SendController
{
    public function __construct(private readonly MessageBusInterface $bus)
    {
    }

    public function __invoke(string $uuid): Response
    {
        $this->bus->dispatch(new LocateBin(42), [new ToClientStamp($uuid), new ExpiresAfterStamp(60)]);

        return new Response('<html><body>sent</body></html>');
    }
}
