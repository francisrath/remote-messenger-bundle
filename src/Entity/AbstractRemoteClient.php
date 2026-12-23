<?php

declare(strict_types=1);

namespace RemoteMessenger\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Extend this in your application: add an id (in a column named "id") and the owner (see RemoteClientInterface::setOwner()), and a
 * named unique constraint on the owner and uuid columns, e.g.
 * #[ORM\UniqueConstraint(name: 'remote_client_owner_uuid', columns: ['owner_id', 'uuid'])]
 *
 * The bundle creates clients with `new YourClient($uuid, $createdAt)`, so keep that constructor.
 */
#[ORM\MappedSuperclass]
abstract class AbstractRemoteClient implements RemoteClientInterface
{
    #[ORM\Column(name: 'uuid', type: Types::STRING, length: 36)]
    protected string $uuid;

    #[ORM\Column(name: 'client_key', type: Types::STRING, length: 32, unique: true)]
    protected string $key;

    #[ORM\Column(name: 'name', type: Types::STRING, length: 255)]
    protected string $name = '';

    #[ORM\Column(name: 'label', type: Types::STRING, length: 255, nullable: true)]
    protected ?string $label = null;

    #[ORM\Column(name: 'software_name', type: Types::STRING, length: 100, nullable: true)]
    protected ?string $softwareName = null;

    #[ORM\Column(name: 'software_version', type: Types::STRING, length: 50, nullable: true)]
    protected ?string $softwareVersion = null;

    /** @var list<string> */
    #[ORM\Column(name: 'capabilities', type: Types::JSON)]
    protected array $capabilities = [];

    /** @var array<mixed> */
    #[ORM\Column(name: 'metadata', type: Types::JSON)]
    protected array $metadata = [];

    #[ORM\Column(name: 'approved', type: Types::BOOLEAN)]
    protected bool $approved = false;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    protected \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'last_seen_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    protected ?\DateTimeImmutable $lastSeenAt = null;

    public function __construct(string $uuid, \DateTimeImmutable $createdAt)
    {
        $this->uuid = $uuid;
        $this->createdAt = $createdAt;
        $this->key = bin2hex(random_bytes(16));
    }

    public function getUuid(): string
    {
        return $this->uuid;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): void
    {
        $this->label = $label;
    }

    public function getDisplayName(): string
    {
        return $this->label ?? $this->name;
    }

    public function getSoftwareName(): ?string
    {
        return $this->softwareName;
    }

    public function getSoftwareVersion(): ?string
    {
        return $this->softwareVersion;
    }

    public function setSoftware(?string $name, ?string $version): void
    {
        $this->softwareName = $name;
        $this->softwareVersion = $version;
    }

    public function getCapabilities(): array
    {
        return $this->capabilities;
    }

    /**
     * @param list<string> $capabilities
     */
    public function setCapabilities(array $capabilities): void
    {
        $this->capabilities = $capabilities;
    }

    public function getMetadata(): array
    {
        return $this->metadata;
    }

    /**
     * @param array<mixed> $metadata
     */
    public function setMetadata(array $metadata): void
    {
        $this->metadata = $metadata;
    }

    public function isApproved(): bool
    {
        return $this->approved;
    }

    public function setApproved(bool $approved): void
    {
        $this->approved = $approved;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function setLastSeenAt(\DateTimeImmutable $lastSeenAt): void
    {
        $this->lastSeenAt = $lastSeenAt;
    }
}
