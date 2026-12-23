<?php

declare(strict_types=1);

namespace RemoteMessenger\Delivery;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use RemoteMessenger\Entity\ReceivedMessage;
use RemoteMessenger\Entity\RemoteClientInterface;
use RemoteMessenger\Entity\RemoteMessage;
use RemoteMessenger\Message\MessageState;

/**
 * The SQL behind MessageDelivery. Each change is one UPDATE that names the states it starts from and reports
 * whether it changed the row, so concurrent requests can't both make it.
 *
 * It writes with DBAL on the entity manager's connection: a message takes part in the application's open
 * transaction, but queueing it doesn't flush the application's entities.
 *
 * @internal
 */
final class MessageStore
{
    /** Waiting, or delivered with a reservation that ran out */
    private const DUE = "state IN ('queued', 'delivered') AND available_at <= :now";

    public function __construct(private readonly ManagerRegistry $doctrine)
    {
    }

    /**
     * @template T
     *
     * @param \Closure(): T $action
     *
     * @return T
     */
    public function transactional(\Closure $action): mixed
    {
        return $this->connection()->transactional(static fn (): mixed => $action());
    }

    public function insert(RemoteClientInterface $client, string $id, string $type, string $body, ?string $replyTo, \DateTimeImmutable $now, ?\DateTimeImmutable $expiresAt): void
    {
        [$clientId, $clientIdType] = $this->clientId($client);
        $this->connection()->insert($this->table(RemoteMessage::class), [
            'id' => $id,
            'client_id' => $clientId,
            'type' => $type,
            'body' => $body,
            'reply_to' => $replyTo,
            'state' => MessageState::Queued->value,
            'attempts' => 0,
            'created_at' => self::utc($now),
            'available_at' => self::utc($now),
            'expires_at' => null !== $expiresAt ? self::utc($expiresAt) : null,
        ], [
            'client_id' => $clientIdType,
            'attempts' => Types::INTEGER,
            'created_at' => Types::DATETIME_IMMUTABLE,
            'available_at' => Types::DATETIME_IMMUTABLE,
            'expires_at' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    public function find(string $id): ?RemoteMessage
    {
        $message = $this->entityManager()
            ->createQuery('SELECT m FROM '.RemoteMessage::class.' m WHERE m.id = :id')
            ->setParameter('id', $id)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
        \assert(null === $message || $message instanceof RemoteMessage);

        return $message;
    }

    /**
     * @return list<RemoteMessage> newest first
     */
    public function findRecent(RemoteClientInterface $client, int $limit): array
    {
        /** @var list<RemoteMessage> $messages */
        $messages = $this->entityManager()
            ->createQuery('SELECT m FROM '.RemoteMessage::class.' m WHERE m.client = :client ORDER BY m.createdAt DESC, m.id DESC')
            ->setParameter('client', $client)
            ->setMaxResults($limit)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $messages;
    }

    /**
     * Whether the client was given this message at least once.
     */
    public function wasDelivered(RemoteClientInterface $client, string $id): bool
    {
        return [] !== $this->ids($client, 'id = :id AND attempts > 0', ['id' => $id], limit: 1);
    }

    /**
     * @return list<string> the messages that can be delivered now, oldest first
     */
    public function deliverable(RemoteClientInterface $client, \DateTimeImmutable $now, int $maxAttempts, int $limit): array
    {
        return $this->ids($client, self::DUE.' AND attempts < :max AND (expires_at IS NULL OR expires_at > :now)', ['now' => $now, 'max' => $maxAttempts], $limit);
    }

    /**
     * @return list<string>
     */
    public function exhausted(RemoteClientInterface $client, \DateTimeImmutable $now, int $maxAttempts): array
    {
        return $this->ids($client, self::DUE.' AND attempts >= :max', ['now' => $now, 'max' => $maxAttempts]);
    }

    /**
     * @return list<string>
     */
    public function overdue(RemoteClientInterface $client, \DateTimeImmutable $now): array
    {
        return $this->ids($client, self::DUE.' AND expires_at <= :now', ['now' => $now]);
    }

    /**
     * @return list<string> the messages that aren't finished
     */
    public function open(RemoteClientInterface $client): array
    {
        return $this->ids($client, "state IN ('queued', 'delivered')", []);
    }

    /**
     * Messages waiting for the client, including those that wait for a retry.
     */
    public function countPending(RemoteClientInterface $client, \DateTimeImmutable $now): int
    {
        return \count($this->ids($client, "(state = 'queued' OR (state = 'delivered' AND available_at <= :now))", ['now' => $now]));
    }

    /**
     * Reserves a deliverable message for the client; false if another request was faster.
     */
    public function reserve(RemoteClientInterface $client, string $id, \DateTimeImmutable $now, \DateTimeImmutable $until): bool
    {
        return $this->update($client, "state = 'delivered', attempts = attempts + 1, available_at = :until", 'id = :id AND '.self::DUE, ['id' => $id, 'now' => $now, 'until' => $until]);
    }

    public function extend(RemoteClientInterface $client, string $id, \DateTimeImmutable $until): bool
    {
        if ([] === $this->ids($client, "id = :id AND state = 'delivered'", ['id' => $id], limit: 1)) {
            return false;
        }
        // Not judged by the number of changed rows: MySQL reports 0 if the time stays the same
        $this->update($client, 'available_at = :until', "id = :id AND state = 'delivered'", ['id' => $id, 'until' => $until]);

        return true;
    }

    /**
     * Ends the reservations of all delivered messages except these, and renews those of these.
     *
     * @param list<string> $holding
     */
    public function keepOnly(RemoteClientInterface $client, array $holding, \DateTimeImmutable $now, \DateTimeImmutable $until): void
    {
        $delivered = "state = 'delivered'";
        if ([] === $holding) {
            $this->update($client, 'available_at = :now', $delivered.' AND available_at > :now', ['now' => $now]);

            return;
        }
        $this->update($client, 'available_at = :now', $delivered.' AND available_at > :now AND id NOT IN (:holding)', ['now' => $now, 'holding' => $holding]);
        $this->update($client, 'available_at = :until', $delivered.' AND id IN (:holding)', ['until' => $until, 'holding' => $holding]);
    }

    /**
     * Accepts late answers too: the client did the work, even if the message counted as failed or expired by then.
     */
    public function acknowledge(RemoteClientInterface $client, string $id, ?string $result, \DateTimeImmutable $now): bool
    {
        return $this->update($client, "state = 'acknowledged', result = :result, reason = NULL, finished_at = :now", "id = :id AND attempts > 0 AND state NOT IN ('acknowledged', 'rejected')", ['id' => $id, 'result' => $result, 'now' => $now]);
    }

    public function retry(RemoteClientInterface $client, string $id, ?string $reason, \DateTimeImmutable $at, int $maxAttempts): bool
    {
        return $this->update($client, "state = 'queued', reason = :reason, available_at = :at", "id = :id AND state = 'delivered' AND attempts < :max", ['id' => $id, 'reason' => $reason, 'at' => $at, 'max' => $maxAttempts]);
    }

    public function reject(RemoteClientInterface $client, string $id, ?string $reason, \DateTimeImmutable $now): bool
    {
        return $this->update($client, "state = 'rejected', reason = :reason, finished_at = :now", "id = :id AND state = 'delivered'", ['id' => $id, 'reason' => $reason, 'now' => $now]);
    }

    public function fail(RemoteClientInterface $client, string $id, \DateTimeImmutable $now): bool
    {
        return $this->update($client, "state = 'failed', finished_at = :now", 'id = :id AND '.self::DUE, ['id' => $id, 'now' => $now]);
    }

    public function expire(RemoteClientInterface $client, string $id, \DateTimeImmutable $now): bool
    {
        return $this->update($client, "state = 'expired', finished_at = :now", "id = :id AND state IN ('queued', 'delivered')", ['id' => $id, 'now' => $now]);
    }

    public function hasReceived(RemoteClientInterface $client, string $messageId): bool
    {
        [$clientId, $clientIdType] = $this->clientId($client);

        return false !== $this->connection()->fetchOne(
            'SELECT 1 FROM '.$this->table(ReceivedMessage::class).' WHERE client_id = ? AND message_id = ?',
            [$clientId, $messageId],
            [$clientIdType, Types::STRING],
        );
    }

    /**
     * @return bool false if a concurrent request received the same message
     */
    public function addReceived(RemoteClientInterface $client, string $messageId, \DateTimeImmutable $now): bool
    {
        [$clientId, $clientIdType] = $this->clientId($client);
        try {
            $this->connection()->insert(
                $this->table(ReceivedMessage::class),
                ['client_id' => $clientId, 'message_id' => $messageId, 'received_at' => self::utc($now)],
                ['client_id' => $clientIdType, 'received_at' => Types::DATETIME_IMMUTABLE],
            );
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Forgets the client's messages, both ways, that were finished before a time.
     */
    public function purgeFinished(RemoteClientInterface $client, \DateTimeImmutable $before): void
    {
        $this->delete(RemoteMessage::class, $client, 'finished_at < :before', $before);
        $this->delete(ReceivedMessage::class, $client, 'received_at < :before', $before);
    }

    /**
     * The foreign keys do this too, but SQLite only enforces them if the application turns that on.
     */
    public function purge(RemoteClientInterface $client): void
    {
        $this->delete(RemoteMessage::class, $client);
        $this->delete(ReceivedMessage::class, $client);
    }

    /**
     * @param class-string $entity
     */
    private function delete(string $entity, RemoteClientInterface $client, ?string $where = null, ?\DateTimeImmutable $before = null): void
    {
        [$clientId, $clientIdType] = $this->clientId($client);
        $params = ['client' => $clientId];
        $types = ['client' => $clientIdType];
        if (null !== $before) {
            $params['before'] = self::utc($before);
            $types['before'] = Types::DATETIME_IMMUTABLE;
        }
        $this->connection()->executeStatement(
            'DELETE FROM '.$this->table($entity).' WHERE client_id = :client'.(null !== $where ? ' AND '.$where : ''),
            $params,
            $types,
        );
    }

    /**
     * @param array<string, string|int|\DateTimeImmutable|list<string>|null> $params
     */
    private function update(RemoteClientInterface $client, string $set, string $where, array $params): bool
    {
        [$params, $types] = $this->parameters($client, $params);

        return $this->connection()->executeStatement(
            'UPDATE '.$this->table(RemoteMessage::class).' SET '.$set.' WHERE client_id = :client AND '.$where,
            $params,
            $types,
        ) > 0;
    }

    /**
     * @param array<string, string|int|\DateTimeImmutable|list<string>|null> $params
     *
     * @return list<string>
     */
    private function ids(RemoteClientInterface $client, string $where, array $params, ?int $limit = null): array
    {
        [$params, $types] = $this->parameters($client, $params);
        $query = $this->connection()->createQueryBuilder()
            ->select('id')
            ->from($this->table(RemoteMessage::class))
            ->where('client_id = :client AND '.$where)
            ->orderBy('created_at')
            ->addOrderBy('id')
            ->setMaxResults($limit)
            ->setParameters($params, $types);
        /** @var list<string> $ids */
        $ids = $query->executeQuery()->fetchFirstColumn();

        return $ids;
    }

    /**
     * @param array<string, string|int|\DateTimeImmutable|list<string>|null> $params
     *
     * @return array{array<string, mixed>, array<string, string|ArrayParameterType>}
     */
    private function parameters(RemoteClientInterface $client, array $params): array
    {
        [$clientId, $clientIdType] = $this->clientId($client);
        $values = ['client' => $clientId];
        $types = ['client' => $clientIdType];
        foreach ($params as $name => $value) {
            $values[$name] = $value instanceof \DateTimeImmutable ? self::utc($value) : $value;
            $types[$name] = match (true) {
                $value instanceof \DateTimeImmutable => Types::DATETIME_IMMUTABLE,
                \is_array($value) => ArrayParameterType::STRING,
                \is_int($value) => Types::INTEGER,
                default => Types::STRING,
            };
        }

        return [$values, $types];
    }

    /**
     * @return array{mixed, string} the client's database id and its Doctrine type
     */
    private function clientId(RemoteClientInterface $client): array
    {
        $metadata = $this->entityManager()->getClassMetadata($client::class);
        $field = $metadata->getSingleIdentifierFieldName();

        return [$metadata->getIdentifierValues($client)[$field] ?? null, $metadata->getTypeOfField($field) ?? Types::INTEGER];
    }

    /**
     * @param class-string $entity
     */
    private function table(string $entity): string
    {
        return $this->entityManager()->getClassMetadata($entity)->getTableName();
    }

    private function connection(): Connection
    {
        return $this->entityManager()->getConnection();
    }

    private function entityManager(): EntityManagerInterface
    {
        $manager = $this->doctrine->getManagerForClass(RemoteMessage::class);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('No Doctrine entity manager handles the entities of RemoteMessengerBundle: add its mapping (see the README, "Setup").');
        }

        return $manager;
    }

    private static function utc(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return $time->setTimezone(new \DateTimeZone('UTC'));
    }
}
