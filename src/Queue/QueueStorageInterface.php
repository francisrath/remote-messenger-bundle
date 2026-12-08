<?php

declare(strict_types=1);

namespace RemoteMessenger\Queue;

use RemoteMessenger\Entity\RemoteClientInterface;
use Symfony\Component\Messenger\Envelope;

/**
 * Stores one queue per client. Envelopes it returns carry a TransportMessageIdStamp with the message id.
 */
interface QueueStorageInterface
{
    /**
     * Queues an envelope; a DelayStamp postpones its delivery.
     */
    public function send(RemoteClientInterface $client, Envelope $envelope): Envelope;

    /**
     * Reserves and returns up to $max messages that are due, oldest first.
     *
     * @return list<Envelope>
     */
    public function receive(RemoteClientInterface $client, int $max): array;

    /**
     * A message of this client's queue by id (reserved or not), or null if the queue has none with that id.
     */
    public function find(RemoteClientInterface $client, string $id): ?Envelope;

    /**
     * Removes the message for good.
     */
    public function delete(RemoteClientInterface $client, Envelope $envelope): void;

    /**
     * Keeps a reserved message reserved for another redelivery period.
     */
    public function keepReserved(RemoteClientInterface $client, Envelope $envelope): void;

    /**
     * The number of messages that are waiting to be fetched.
     */
    public function countPending(RemoteClientInterface $client): int;

    /**
     * Removes every message of the client's queue.
     *
     * @return list<Envelope> the removed messages
     */
    public function purge(RemoteClientInterface $client): array;
}
