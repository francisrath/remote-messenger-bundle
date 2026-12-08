<?php

declare(strict_types=1);

namespace RemoteMessenger\Queue;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\Persistence\ConnectionRegistry;
use RemoteMessenger\Entity\RemoteClientInterface;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * One Messenger Doctrine transport per client queue, all in the same table, created with the public factory.
 */
final class DoctrineQueueStorage implements QueueStorageInterface
{
    public const TABLE_NAME = 'messenger_messages';

    /** @var array<string, DoctrineTransport> */
    private array $transports = [];

    public function __construct(
        private readonly DoctrineTransportFactory $transportFactory,
        private readonly ConnectionRegistry $connections,
        private readonly SerializerInterface $serializer,
        private readonly string $connectionName,
        private readonly int $redeliverAfterSeconds,
    ) {
    }

    public function send(RemoteClientInterface $client, Envelope $envelope): Envelope
    {
        return $this->transport($client)->send($envelope);
    }

    public function receive(RemoteClientInterface $client, int $max): array
    {
        return array_values([...$this->transport($client)->get($max)]);
    }

    public function find(RemoteClientInterface $client, string $id): ?Envelope
    {
        return $this->transport($client)->find($id);
    }

    public function delete(RemoteClientInterface $client, Envelope $envelope): void
    {
        $this->transport($client)->ack($envelope);
    }

    public function keepReserved(RemoteClientInterface $client, Envelope $envelope): void
    {
        $this->transport($client)->keepalive($envelope);
    }

    public function countPending(RemoteClientInterface $client): int
    {
        return $this->transport($client)->getMessageCount();
    }

    public function purge(RemoteClientInterface $client): array
    {
        // The transport only lists messages that are due; reserved and delayed ones are found by id
        try {
            $connection = $this->connections->getConnection($this->connectionName);
            \assert($connection instanceof Connection);
            $ids = $connection->fetchFirstColumn(
                'SELECT id FROM '.self::TABLE_NAME.' WHERE queue_name = ?',
                [$client->getQueueName()],
            );
        } catch (TableNotFoundException) {
            return [];
        }

        $removed = [];
        foreach ($ids as $id) {
            \assert(\is_scalar($id));
            $envelope = $this->find($client, (string) $id);
            if (null !== $envelope) {
                $this->delete($client, $envelope);
                $removed[] = $envelope;
            }
        }

        return $removed;
    }

    /**
     * A transport of the queue table, used to add the table to the schema Doctrine generates.
     *
     * @internal
     */
    public function schemaTransport(): DoctrineTransport
    {
        return $this->createTransport('remote_messenger');
    }

    private function transport(RemoteClientInterface $client): DoctrineTransport
    {
        $queueName = $client->getQueueName();

        return $this->transports[$queueName] ??= $this->createTransport($queueName);
    }

    private function createTransport(string $queueName): DoctrineTransport
    {
        $transport = $this->transportFactory->createTransport(
            'doctrine://'.$this->connectionName,
            [
                'table_name' => self::TABLE_NAME,
                'queue_name' => $queueName,
                'redeliver_timeout' => $this->redeliverAfterSeconds,
                'use_notify' => false,
            ],
            $this->serializer,
        );
        \assert($transport instanceof DoctrineTransport);

        return $transport;
    }
}
