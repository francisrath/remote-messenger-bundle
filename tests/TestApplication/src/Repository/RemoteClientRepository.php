<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\TestApplication\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use RemoteMessenger\Client\RemoteClientRepositoryInterface;
use RemoteMessenger\Tests\TestApplication\Entity\RemoteClient;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends ServiceEntityRepository<RemoteClient>
 */
final class RemoteClientRepository extends ServiceEntityRepository implements RemoteClientRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RemoteClient::class);
    }

    public function findByOwner(UserInterface $owner): array
    {
        return array_values($this->findBy(['owner' => $owner], ['name' => 'ASC']));
    }
}
