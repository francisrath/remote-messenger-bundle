<?php

declare(strict_types=1);

namespace RemoteMessenger\Client;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RemoteMessenger\Entity\AbstractRemoteClient;
use RemoteMessenger\Entity\RemoteClientInterface;
use RemoteMessenger\Event\ClientRegisteredEvent;
use RemoteMessenger\Event\ClientUpdatedEvent;
use RemoteMessenger\Event\MessageExpiredEvent;
use RemoteMessenger\Queue\QueueStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class RemoteClientManager implements RemoteClientManagerInterface
{
    /**
     * @param class-string<AbstractRemoteClient> $clientClass
     */
    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly QueueStorageInterface $queues,
        private readonly EventDispatcherInterface $events,
        private readonly ClockInterface $clock,
        private readonly string $clientClass,
        private readonly int $onlineWindowSeconds,
    ) {
        if (!is_a($clientClass, AbstractRemoteClient::class, true)) {
            throw new \InvalidArgumentException(\sprintf('remote_messenger.client_class must extend %s, "%s" does not.', AbstractRemoteClient::class, $clientClass));
        }
    }

    public function find(string $uuid, UserInterface $owner): ?RemoteClientInterface
    {
        foreach ($this->findByUuid($uuid) as $client) {
            if ($client->isOwnedBy($owner)) {
                return $client;
            }
        }

        return null;
    }

    public function findByQueueName(string $queueName): ?RemoteClientInterface
    {
        return $this->entityManager()->getRepository($this->clientClass)->findOneBy(['queueName' => $queueName]);
    }

    public function findByUuid(string $uuid): array
    {
        return array_values($this->entityManager()->getRepository($this->clientClass)->findBy(['uuid' => strtolower($uuid)]));
    }

    public function findByOwner(UserInterface $owner): array
    {
        $repository = $this->entityManager()->getRepository($this->clientClass);
        if ($repository instanceof RemoteClientRepositoryInterface) {
            return $repository->findByOwner($owner);
        }

        // Loads every client; RemoteClientRepositoryInterface lets the application use a query
        return array_values(array_filter($this->findAll(), static fn (RemoteClientInterface $c): bool => $c->isOwnedBy($owner)));
    }

    public function findAll(): array
    {
        return array_values($this->entityManager()->getRepository($this->clientClass)->findBy([], ['name' => 'ASC']));
    }

    public function isOnline(RemoteClientInterface $client): bool
    {
        $lastSeen = $client->getLastSeenAt();

        return null !== $lastSeen
            && $lastSeen->getTimestamp() >= $this->clock->now()->getTimestamp() - $this->onlineWindowSeconds;
    }

    public function countPending(RemoteClientInterface $client): int
    {
        return $this->queues->countPending($client);
    }

    public function approve(RemoteClientInterface $client): void
    {
        $this->entity($client)->setApproved(true);
        $this->entityManager()->flush();
    }

    public function rename(RemoteClientInterface $client, string $name): void
    {
        $this->entity($client)->setName($name);
        $this->entityManager()->flush();
    }

    public function delete(RemoteClientInterface $client): void
    {
        foreach ($this->queues->purge($client) as $envelope) {
            $this->events->dispatch(new MessageExpiredEvent($client, $envelope));
        }
        $this->entityManager()->remove($client);
        $this->entityManager()->flush();
    }

    /**
     * Creates the client or updates it from what it sent; also records it as seen.
     *
     * @param list<string> $capabilities
     * @param array<mixed> $metadata
     * @param \Closure(AbstractRemoteClient): void $authorize called before anything is saved
     *
     * @internal used by the register endpoint
     */
    public function register(
        string $uuid,
        UserInterface $owner,
        bool $approveNew,
        string $name,
        ?string $softwareName,
        ?string $softwareVersion,
        array $capabilities,
        array $metadata,
        \Closure $authorize,
    ): AbstractRemoteClient {
        $now = $this->clock->now();
        $client = $this->find($uuid, $owner);
        $isNew = null === $client;
        if ($isNew) {
            $client = new $this->clientClass(strtolower($uuid), $now);
            $client->setOwner($owner);
            $client->setApproved($approveNew);
        }
        $client = $this->entity($client);
        $authorize($client);

        $before = [$client->getName(), $client->getSoftwareName(), $client->getSoftwareVersion(), $client->getCapabilities(), $client->getMetadata()];
        $client->setName($name);
        $client->setSoftware($softwareName, $softwareVersion);
        $client->setCapabilities($capabilities);
        $client->setMetadata($metadata);
        $client->setLastSeenAt($now);
        $changed = $before !== [$name, $softwareName, $softwareVersion, $capabilities, $metadata];

        if ($isNew) {
            $this->entityManager()->persist($client);
        }
        $this->entityManager()->flush();

        if ($isNew) {
            $this->events->dispatch(new ClientRegisteredEvent($client));
        } elseif ($changed) {
            $this->events->dispatch(new ClientUpdatedEvent($client));
        }

        return $client;
    }

    /**
     * @internal records a fetch or another sign of life
     */
    public function markSeen(RemoteClientInterface $client): void
    {
        $this->entity($client)->setLastSeenAt($this->clock->now());
        $this->entityManager()->flush();
    }

    private function entity(RemoteClientInterface $client): AbstractRemoteClient
    {
        if (!$client instanceof AbstractRemoteClient) {
            throw new \InvalidArgumentException(\sprintf('Expected an instance of %s.', AbstractRemoteClient::class));
        }

        return $client;
    }

    private function entityManager(): EntityManagerInterface
    {
        $manager = $this->doctrine->getManagerForClass($this->clientClass);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException(\sprintf('No Doctrine entity manager handles %s.', $this->clientClass));
        }

        return $manager;
    }
}
