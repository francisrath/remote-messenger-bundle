<?php

declare(strict_types=1);

namespace RemoteMessenger\Transport;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RemoteMessenger\Client\RemoteClientManagerInterface;
use RemoteMessenger\Entity\RemoteClientInterface;
use RemoteMessenger\Event\MessageQueuedEvent;
use RemoteMessenger\Exception\RemoteMessengerException;
use RemoteMessenger\Message\RemoteMessageRegistryInterface;
use RemoteMessenger\Queue\QueueStorageInterface;
use RemoteMessenger\Security\RemoteClientVoter;
use RemoteMessenger\Stamp\ExpiresAfterStamp;
use RemoteMessenger\Stamp\QueuedStamp;
use RemoteMessenger\Stamp\ToClientStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Queues messages for remote clients. It can't be consumed: clients fetch their messages over HTTP.
 */
final class RemoteMessengerTransport implements TransportInterface
{
    public function __construct(
        private readonly RemoteClientManagerInterface $clients,
        private readonly QueueStorageInterface $queues,
        private readonly RemoteMessageRegistryInterface $registry,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly ClockInterface $clock,
        private readonly EventDispatcherInterface $events,
        private readonly string $transportName,
        private readonly ?int $defaultTtlSeconds,
    ) {
    }

    public function send(Envelope $envelope): Envelope
    {
        $message = $envelope->getMessage();
        $type = $this->registry->getType($message::class)
            ?? throw new RemoteMessengerException(\sprintf('%s has no #[AsRemoteMessage] attribute, so it can\'t be sent to remote clients.', $message::class));
        $client = $this->resolveClient($envelope->last(ToClientStamp::class)
            ?? throw new RemoteMessengerException(\sprintf('A %s message has no ToClientStamp: remote messages are only sent to one client.', $type)));

        if (!$client->isApproved()) {
            throw new RemoteMessengerException(\sprintf('The client %s isn\'t approved yet.', $client->getUuid()));
        }
        if (!\in_array($type, $client->getCapabilities(), true)) {
            throw new RemoteMessengerException(\sprintf('The client %s doesn\'t handle "%s" messages.', $client->getUuid(), $type));
        }
        // Without a token (console, worker) the application itself sends; with one, the user needs permission
        if (null !== $this->tokenStorage->getToken() && !$this->authorizationChecker->isGranted(RemoteClientVoter::SEND, $client)) {
            throw new AccessDeniedException(\sprintf('You may not send messages to the client %s.', $client->getUuid()));
        }

        $now = $this->clock->now();
        $ttl = $envelope->last(ExpiresAfterStamp::class)->seconds ?? $this->defaultTtlSeconds;
        $envelope = $envelope->withoutAll(QueuedStamp::class)->with(new QueuedStamp(
            $this->transportName,
            $now,
            null !== $ttl ? $now->modify(\sprintf('+%d seconds', $ttl)) : null,
        ));

        $envelope = $this->queues->send($client, $envelope);
        $this->events->dispatch(new MessageQueuedEvent($client, $envelope));

        return $envelope;
    }

    public function get(): iterable
    {
        throw new LogicException('The remote-messenger transport can\'t be consumed: remote clients fetch their messages over HTTP.');
    }

    public function ack(Envelope $envelope): void
    {
        throw new LogicException('The remote-messenger transport can\'t be consumed.');
    }

    public function reject(Envelope $envelope): void
    {
        throw new LogicException('The remote-messenger transport can\'t be consumed.');
    }

    private function resolveClient(ToClientStamp $stamp): RemoteClientInterface
    {
        if (null !== $stamp->queueName) {
            return $this->clients->findByQueueName($stamp->queueName)
                ?? throw new RemoteMessengerException(\sprintf('There is no client %s.', $stamp->clientUuid));
        }

        $clients = $this->clients->findByUuid($stamp->clientUuid);

        return match (\count($clients)) {
            1 => $clients[0],
            0 => throw new RemoteMessengerException(\sprintf('There is no client %s.', $stamp->clientUuid)),
            default => throw new RemoteMessengerException(\sprintf('Several users registered a client %s: pass the client to ToClientStamp, not its UUID.', $stamp->clientUuid)),
        };
    }
}
