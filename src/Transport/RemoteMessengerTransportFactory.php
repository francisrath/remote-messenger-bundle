<?php

declare(strict_types=1);

namespace RemoteMessenger\Transport;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RemoteMessenger\Client\RemoteClientManagerInterface;
use RemoteMessenger\Message\RemoteMessageRegistryInterface;
use RemoteMessenger\Queue\QueueStorageInterface;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Creates the send-only "remote-messenger://" transport.
 *
 * @implements TransportFactoryInterface<RemoteMessengerTransport>
 */
final class RemoteMessengerTransportFactory implements TransportFactoryInterface
{
    public function __construct(
        private readonly RemoteClientManagerInterface $clients,
        private readonly QueueStorageInterface $queues,
        private readonly RemoteMessageRegistryInterface $registry,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly ClockInterface $clock,
        private readonly EventDispatcherInterface $events,
        private readonly ?int $defaultTtlSeconds,
    ) {
    }

    /**
     * @param array<mixed> $options
     */
    public function createTransport(#[\SensitiveParameter] string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        if ('remote-messenger://' !== $dsn) {
            throw new InvalidArgumentException(\sprintf('The remote-messenger transport takes no options in its DSN, use "remote-messenger://" (got "%s"). The Doctrine connection is set with remote_messenger.connection.', $dsn));
        }

        return new RemoteMessengerTransport(
            $this->clients,
            $this->queues,
            $this->registry,
            $this->tokenStorage,
            $this->authorizationChecker,
            $this->clock,
            $this->events,
            \is_string($options['transport_name'] ?? null) ? $options['transport_name'] : 'remote',
            $this->defaultTtlSeconds,
        );
    }

    /**
     * @param array<mixed> $options
     */
    public function supports(#[\SensitiveParameter] string $dsn, array $options): bool
    {
        return str_starts_with($dsn, 'remote-messenger://');
    }
}
