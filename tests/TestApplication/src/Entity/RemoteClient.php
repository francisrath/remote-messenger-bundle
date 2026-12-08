<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\TestApplication\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use RemoteMessenger\Entity\AbstractRemoteClient;
use RemoteMessenger\Tests\TestApplication\Repository\RemoteClientRepository;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: RemoteClientRepository::class)]
#[ORM\Table(name: 'remote_clients')]
#[ORM\UniqueConstraint(name: 'remote_client_owner_uuid', columns: ['owner_id', 'uuid'])]
class RemoteClient extends AbstractRemoteClient
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column(type: Types::INTEGER)]
    protected int $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    public function setOwner(UserInterface $owner): void
    {
        \assert($owner instanceof User);
        $this->owner = $owner;
    }

    public function isOwnedBy(UserInterface $user): bool
    {
        return $user instanceof User && $user->getId() === $this->owner->getId();
    }
}
