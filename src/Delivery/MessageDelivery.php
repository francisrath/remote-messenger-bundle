<?php

declare(strict_types=1);

namespace RemoteMessenger\Delivery;

use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RemoteMessenger\Entity\RemoteClientInterface;
use RemoteMessenger\Event\MessageAcknowledgedEvent;
use RemoteMessenger\Event\MessageExpiredEvent;
use RemoteMessenger\Event\MessageFetchedEvent;
use RemoteMessenger\Event\MessageRejectedEvent;
use RemoteMessenger\Message\RemoteMessageRegistryInterface;
use RemoteMessenger\Queue\QueueStorageInterface;
use RemoteMessenger\Stamp\QueuedStamp;
use RemoteMessenger\Stamp\ReplyToStamp;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use RemoteMessenger\Exception\MessageRejectedException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Hands queued messages to clients and processes their answers.
 *
 * @internal
 */
final class MessageDelivery
{
    public const MAX_MESSAGES_PER_FETCH = 100;

    public function __construct(
        private readonly QueueStorageInterface $queues,
        private readonly RemoteMessageRegistryInterface $registry,
        private readonly NormalizerInterface $normalizer,
        private readonly EventDispatcherInterface $events,
        private readonly ClockInterface $clock,
        private readonly ContainerInterface $retryStrategies,
        private readonly ContainerInterface $failureSenders,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Waits up to $waitSeconds for messages and returns them in their wire form.
     *
     * @return list<array<string, mixed>>
     */
    public function fetch(RemoteClientInterface $client, int $waitSeconds, int $maxMessages): array
    {
        $deadline = $this->clock->now()->getTimestamp() + $waitSeconds;
        while (true) {
            $messages = $this->receive($client, $maxMessages);
            if ([] !== $messages || $this->clock->now()->getTimestamp() >= $deadline) {
                return $messages;
            }
            // Checks the queue once a second; a push wake-up (LISTEN/NOTIFY, Mercure) would avoid that
            $this->clock->sleep(1);
        }
    }

    /**
     * @param array<mixed>|null $result
     */
    public function acknowledge(RemoteClientInterface $client, string $id, ?array $result): void
    {
        $envelope = $this->queues->find($client, $id);
        if (null === $envelope) {
            return;
        }
        $this->queues->delete($client, $envelope);
        $this->events->dispatch(new MessageAcknowledgedEvent($client, $envelope, $result));
    }

    /**
     * @return bool false if the client's queue has no message with this id
     */
    public function reject(RemoteClientInterface $client, string $id, ?string $reason, bool $retry): bool
    {
        $envelope = $this->queues->find($client, $id);
        if (null === $envelope) {
            return false;
        }

        $retryStrategy = $this->retryStrategy($envelope);
        $willRetry = $retry && null !== $retryStrategy && $retryStrategy->isRetryable($envelope);
        if ($willRetry) {
            \assert(null !== $retryStrategy);
            $retryCount = RedeliveryStamp::getRetryCountFromEnvelope($envelope) + 1;
            $this->queues->send($client, $envelope
                ->withoutAll(DelayStamp::class)
                ->withoutAll(RedeliveryStamp::class)
                ->with(new RedeliveryStamp($retryCount), new DelayStamp($retryStrategy->getWaitingTime($envelope))));
        }
        if (!$willRetry) {
            $this->sendToFailureTransport($client, $envelope, $reason);
        }
        $this->queues->delete($client, $envelope);
        $this->events->dispatch(new MessageRejectedEvent($client, $envelope, $reason, $willRetry));

        return true;
    }

    /**
     * @return bool false if the client's queue has no message with this id
     */
    public function extend(RemoteClientInterface $client, string $id): bool
    {
        $envelope = $this->queues->find($client, $id);
        if (null === $envelope) {
            return false;
        }
        $this->queues->keepReserved($client, $envelope);

        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function receive(RemoteClientInterface $client, int $maxMessages): array
    {
        $messages = [];
        // Expired and unreadable messages are dropped, so ask again until enough are found or the queue is empty
        while (\count($messages) < $maxMessages) {
            $envelopes = $this->queues->receive($client, $maxMessages - \count($messages));
            if ([] === $envelopes) {
                break;
            }
            foreach ($envelopes as $envelope) {
                $message = $this->toWire($client, $envelope);
                if (null !== $message) {
                    $messages[] = $message;
                }
            }
        }

        return $messages;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function toWire(RemoteClientInterface $client, Envelope $envelope): ?array
    {
        $id = $envelope->last(TransportMessageIdStamp::class)?->getId();
        $id = \is_scalar($id) ? (string) $id : '';
        $queued = $envelope->last(QueuedStamp::class);
        $type = $this->registry->getType($envelope->getMessage()::class);
        if (null === $type || null === $queued) {
            // e.g. the class was removed or lost its attribute since the message was queued
            $this->logger->error('Dropped remote message {id} for client {client}: it can\'t be decoded or has no wire type.', ['id' => $id, 'client' => $client->getUuid()]);
            $this->queues->delete($client, $envelope);

            return null;
        }

        if (null !== $queued->expiresAt && $queued->expiresAt <= $this->clock->now()) {
            $this->queues->delete($client, $envelope);
            $this->events->dispatch(new MessageExpiredEvent($client, $envelope));

            return null;
        }

        $attempt = RedeliveryStamp::getRetryCountFromEnvelope($envelope) + 1;
        $this->events->dispatch(new MessageFetchedEvent($client, $envelope, $attempt));

        return [
            'id' => $id,
            'type' => $type,
            'body' => (object) $this->normalizer->normalize($envelope->getMessage(), 'json'),
            'created_at' => self::formatTime($queued->queuedAt),
            'expires_at' => null !== $queued->expiresAt ? self::formatTime($queued->expiresAt) : null,
            'attempt' => $attempt,
            'reply_to' => $envelope->last(ReplyToStamp::class)?->messageId,
        ];
    }

    /**
     * Like Messenger's SendFailedMessageToFailureTransportListener does for messages whose handling failed.
     */
    private function sendToFailureTransport(RemoteClientInterface $client, Envelope $envelope, ?string $reason): void
    {
        $transportName = $envelope->last(QueuedStamp::class)?->transportName;
        if (null === $transportName || !$this->failureSenders->has($transportName)) {
            return;
        }
        $failureSender = $this->failureSenders->get($transportName);
        \assert($failureSender instanceof SenderInterface);

        $error = new MessageRejectedException(\sprintf('Rejected by remote client %s: %s', $client->getUuid(), $reason ?? 'no reason given'));
        $this->logger->info('Rejected remote message {id} will be sent to the failure transport.', ['id' => $envelope->last(TransportMessageIdStamp::class)?->getId()]);
        $failureSender->send($envelope->withoutAll(DelayStamp::class)->with(
            new SentToFailureTransportStamp($transportName),
            new DelayStamp(0),
            new RedeliveryStamp(0),
            ErrorDetailsStamp::create($error),
        ));
    }

    private function retryStrategy(Envelope $envelope): ?RetryStrategyInterface
    {
        $transportName = $envelope->last(QueuedStamp::class)?->transportName;
        if (null === $transportName || !$this->retryStrategies->has($transportName)) {
            return null;
        }
        $strategy = $this->retryStrategies->get($transportName);

        return $strategy instanceof RetryStrategyInterface ? $strategy : null;
    }

    public static function formatTime(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
