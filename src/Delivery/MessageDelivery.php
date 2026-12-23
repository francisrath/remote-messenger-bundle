<?php

declare(strict_types=1);

namespace RemoteMessenger\Delivery;

use Psr\EventDispatcher\EventDispatcherInterface;
use RemoteMessenger\Entity\RemoteClientInterface;
use RemoteMessenger\Entity\RemoteMessage;
use RemoteMessenger\Event\MessageAcknowledgedEvent;
use RemoteMessenger\Event\MessageExpiredEvent;
use RemoteMessenger\Event\MessageFailedEvent;
use RemoteMessenger\Event\MessageFetchedEvent;
use RemoteMessenger\Event\MessageQueuedEvent;
use RemoteMessenger\Event\MessageRejectedEvent;
use RemoteMessenger\Message\MessageTrackerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Queues messages, hands them to clients and processes their answers.
 *
 * Every change and its event share a transaction: if a listener fails, the change is undone and the client's
 * next request makes it again, so no outcome gets lost.
 *
 * @internal use MessageTrackerInterface
 */
final class MessageDelivery implements MessageTrackerInterface
{
    public const MAX_MESSAGES_PER_FETCH = 100;

    public function __construct(
        private readonly MessageStore $store,
        private readonly EventDispatcherInterface $events,
        private readonly ClockInterface $clock,
        private readonly int $redeliverAfterSeconds,
        private readonly int $maxAttempts,
        private readonly int $retryDelaySeconds,
        private readonly int $keepFinishedSeconds,
    ) {
    }

    /**
     * @return string the message's id
     */
    public function queue(RemoteClientInterface $client, string $type, string $body, ?string $replyTo, ?int $ttlSeconds): string
    {
        $id = Uuid::v7()->toRfc4122();
        $now = $this->clock->now();
        $expiresAt = null !== $ttlSeconds ? $now->modify(\sprintf('+%d seconds', $ttlSeconds)) : null;
        $this->store->transactional(function () use ($client, $id, $type, $body, $replyTo, $now, $expiresAt): void {
            $this->store->insert($client, $id, $type, $body, $replyTo, $now, $expiresAt);
            $this->events->dispatch(new MessageQueuedEvent($client, $this->message($id)));
        });

        return $id;
    }

    /**
     * Waits up to $waitSeconds for messages and returns them in their wire form.
     *
     * @param list<string>|null $holding the messages the client is still working on: all others it was given
     *                                   are delivered again at once; null: it doesn't say
     *
     * @return list<array<string, mixed>>
     */
    public function fetch(RemoteClientInterface $client, int $waitSeconds, int $maxMessages, ?array $holding): array
    {
        if (null !== $holding) {
            $this->store->keepOnly($client, $holding, $this->clock->now(), $this->reservedUntil());
        }
        $this->settle($client);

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
        $json = null !== $result ? json_encode((object) $result, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION) : null;
        $this->store->transactional(function () use ($client, $id, $json): void {
            if ($this->store->acknowledge($client, $id, $json, $this->clock->now())) {
                $this->events->dispatch(new MessageAcknowledgedEvent($client, $this->message($id)));
            }
        });
    }

    /**
     * @return bool false if the client has no such message to reject
     */
    public function reject(RemoteClientInterface $client, string $id, ?string $reason, bool $retry): bool
    {
        return $this->store->transactional(function () use ($client, $id, $reason, $retry): bool {
            $now = $this->clock->now();
            $willRetry = $retry && $this->store->retry($client, $id, $reason, $now->modify(\sprintf('+%d seconds', $this->retryDelaySeconds)), $this->maxAttempts);
            if (!$willRetry && !$this->store->reject($client, $id, $reason, $now)) {
                return false;
            }
            $this->events->dispatch(new MessageRejectedEvent($client, $this->message($id), $willRetry));

            return true;
        });
    }

    /**
     * @return bool false if the client has no such message in work
     */
    public function extend(RemoteClientInterface $client, string $id): bool
    {
        return $this->store->extend($client, $id, $this->reservedUntil());
    }

    /**
     * Whether the client was given this message (and it isn't forgotten yet).
     */
    public function wasDelivered(RemoteClientInterface $client, string $id): bool
    {
        return $this->store->wasDelivered($client, $id);
    }

    /**
     * Runs the handler unless the client sent a message with this id before. If the handler fails, the id is
     * forgotten again, so the client can repeat the request.
     *
     * @param \Closure(): void $handler
     */
    public function receiveOnce(RemoteClientInterface $client, string $messageId, \Closure $handler): void
    {
        if ($this->store->hasReceived($client, $messageId)) {
            return;
        }
        try {
            $this->store->transactional(function () use ($client, $messageId, $handler): void {
                if (!$this->store->addReceived($client, $messageId, $this->clock->now())) {
                    throw new AlreadyReceivedException();
                }
                $handler();
            });
        } catch (AlreadyReceivedException) {
            // A concurrent request with the same id was faster. Thrown to roll back the transaction, which
            // PostgreSQL refuses to continue after a failed insert
        }
    }

    public function find(string $id): ?RemoteMessage
    {
        $message = $this->store->find($id);
        if (null === $message || $message->getState()->isFinished()) {
            return $message;
        }
        $this->settle($message->getClient());

        return $this->store->find($id);
    }

    public function findRecent(RemoteClientInterface $client, int $limit = 50): array
    {
        $this->settle($client);

        return $this->store->findRecent($client, $limit);
    }

    public function countPending(RemoteClientInterface $client): int
    {
        $this->settle($client);

        return $this->store->countPending($client, $this->clock->now());
    }

    /**
     * Brings the client's messages up to date and forgets those that finished long ago. Runs with the client's
     * heartbeat, so the table stays small without a cron job.
     */
    public function cleanUp(RemoteClientInterface $client): void
    {
        $this->settle($client);
        $this->store->purgeFinished($client, $this->clock->now()->modify(\sprintf('-%d seconds', $this->keepFinishedSeconds)));
    }

    /**
     * Drops all messages of a client that is about to be deleted.
     */
    public function drop(RemoteClientInterface $client): void
    {
        $now = $this->clock->now();
        foreach ($this->store->open($client) as $id) {
            $this->expire($client, $id, $now);
        }
        $this->store->purge($client);
    }

    /**
     * Marks messages that expired or used up their attempts. Nothing runs in the background, so this happens
     * whenever somebody looks: the client when it fetches, the application when it asks for the state.
     */
    private function settle(RemoteClientInterface $client): void
    {
        $now = $this->clock->now();
        foreach ($this->store->exhausted($client, $now, $this->maxAttempts) as $id) {
            $this->store->transactional(function () use ($client, $id, $now): void {
                if ($this->store->fail($client, $id, $now)) {
                    $this->events->dispatch(new MessageFailedEvent($client, $this->message($id)));
                }
            });
        }
        foreach ($this->store->overdue($client, $now) as $id) {
            $this->expire($client, $id, $now);
        }
    }

    private function expire(RemoteClientInterface $client, string $id, \DateTimeImmutable $now): void
    {
        $this->store->transactional(function () use ($client, $id, $now): void {
            if ($this->store->expire($client, $id, $now)) {
                $this->events->dispatch(new MessageExpiredEvent($client, $this->message($id)));
            }
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function receive(RemoteClientInterface $client, int $maxMessages): array
    {
        $messages = [];
        foreach ($this->store->deliverable($client, $this->clock->now(), $this->maxAttempts, $maxMessages) as $id) {
            $message = $this->store->transactional(function () use ($client, $id): ?RemoteMessage {
                if (!$this->store->reserve($client, $id, $this->clock->now(), $this->reservedUntil())) {
                    return null;
                }
                $message = $this->message($id);
                $this->events->dispatch(new MessageFetchedEvent($client, $message));

                return $message;
            });
            if (null !== $message) {
                $messages[] = self::toWire($message);
            }
        }

        return $messages;
    }

    /**
     * @return array<string, mixed>
     */
    private static function toWire(RemoteMessage $message): array
    {
        $expiresAt = $message->getExpiresAt();

        return [
            'id' => $message->getId(),
            'type' => $message->getType(),
            'body' => json_decode($message->getBodyJson(), false, 512, \JSON_THROW_ON_ERROR),
            'created_at' => self::formatTime($message->getCreatedAt()),
            'expires_at' => null !== $expiresAt ? self::formatTime($expiresAt) : null,
            'attempt' => $message->getAttempts(),
            'reply_to' => $message->getReplyTo(),
        ];
    }

    private function message(string $id): RemoteMessage
    {
        return $this->store->find($id) ?? throw new \LogicException(\sprintf('The message %s was just changed and is gone.', $id));
    }

    private function reservedUntil(): \DateTimeImmutable
    {
        return $this->clock->now()->modify(\sprintf('+%d seconds', $this->redeliverAfterSeconds));
    }

    public static function formatTime(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
