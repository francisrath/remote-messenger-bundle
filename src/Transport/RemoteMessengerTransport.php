<?php

declare(strict_types=1);

namespace RemoteMessenger\Transport;

use RemoteMessenger\Client\RemoteClientManagerInterface;
use RemoteMessenger\Delivery\MessageDelivery;
use RemoteMessenger\Entity\RemoteClientInterface;
use RemoteMessenger\Exception\RemoteMessengerException;
use RemoteMessenger\Message\RemoteMessageRegistryInterface;
use RemoteMessenger\Security\RemoteClientVoter;
use RemoteMessenger\Stamp\ExpiresAfterStamp;
use RemoteMessenger\Stamp\ReplyToStamp;
use RemoteMessenger\Stamp\ToClientStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Queues messages for remote clients. It can't be consumed: clients fetch their messages over HTTP.
 */
final class RemoteMessengerTransport implements TransportInterface
{
    public function __construct(
        private readonly RemoteClientManagerInterface $clients,
        private readonly MessageDelivery $delivery,
        private readonly RemoteMessageRegistryInterface $registry,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly NormalizerInterface $normalizer,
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

        // Stored as the JSON the client gets: a message that can't be normalized fails here, not at the client,
        // and renaming its class later doesn't affect it
        $body = json_encode((object) $this->normalizer->normalize($message, 'json'), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
        $id = $this->delivery->queue(
            $client,
            $type,
            $body,
            $envelope->last(ReplyToStamp::class)?->messageId,
            $envelope->last(ExpiresAfterStamp::class)->seconds ?? $this->defaultTtlSeconds,
        );

        return $envelope->with(new TransportMessageIdStamp($id));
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
        if (null !== $stamp->clientKey) {
            return $this->clients->findByKey($stamp->clientKey)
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
