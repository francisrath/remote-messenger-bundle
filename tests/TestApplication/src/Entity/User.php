<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\TestApplication\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'users')]
class User implements UserInterface
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column(type: Types::INTEGER)]
    private int $id;

    public function __construct(
        #[ORM\Column(type: Types::STRING, length: 180, unique: true)]
        private string $username,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function rename(string $username): void
    {
        $this->username = $username;
    }

    public function getUserIdentifier(): string
    {
        \assert('' !== $this->username);

        return $this->username;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function eraseCredentials(): void
    {
    }
}
