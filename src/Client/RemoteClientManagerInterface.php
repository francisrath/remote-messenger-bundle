<?php

declare(strict_types=1);

namespace RemoteMessenger\Client;

use RemoteMessenger\Entity\RemoteClientInterface;
use Symfony\Component\Security\Core\User\UserInterface;

interface RemoteClientManagerInterface
{
    public function find(string $uuid, UserInterface $owner): ?RemoteClientInterface;

    /**
     * The client a FromClientStamp or ToClientStamp names (by RemoteClientInterface::getKey()).
     */
    public function findByKey(string $key): ?RemoteClientInterface;

    /**
     * @return list<RemoteClientInterface> the clients with this UUID (one per owner that registered it)
     */
    public function findByUuid(string $uuid): array;

    /**
     * Uses the client repository's findByOwner() if it implements RemoteClientRepositoryInterface.
     *
     * @return list<RemoteClientInterface>
     */
    public function findByOwner(UserInterface $owner): array;

    /**
     * @return list<RemoteClientInterface>
     */
    public function findAll(): array;

    /**
     * Whether the client fetched or sent a heartbeat within the online window.
     */
    public function isOnline(RemoteClientInterface $client): bool;

    /**
     * The number of messages waiting for the client.
     */
    public function countPending(RemoteClientInterface $client): int;

    /**
     * Lets an unapproved client receive messages (with registration: approval).
     */
    public function approve(RemoteClientInterface $client): void;

    /**
     * Gives the client a label, shown instead of the name the client gave itself; null removes it.
     */
    public function rename(RemoteClientInterface $client, ?string $label): void;

    /**
     * Deletes the client and its messages; those that weren't finished are reported as expired.
     */
    public function delete(RemoteClientInterface $client): void;
}
