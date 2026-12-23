<?php

declare(strict_types=1);

namespace RemoteMessenger\Entity;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A remote client: identified by its own UUID together with its owner, the user that registered it.
 *
 * The application maps the owner (typically a ManyToOne to its user entity) and implements setOwner() and
 * isOwnedBy(); everything else comes with AbstractRemoteClient.
 */
interface RemoteClientInterface
{
    public function getUuid(): string;

    /**
     * Called once, when the user registers the client.
     */
    public function setOwner(UserInterface $owner): void;

    /**
     * Whether this user registered the client; compare stable ids, not user names, which can change.
     */
    public function isOwnedBy(UserInterface $user): bool;

    /**
     * A random key, unique among all clients (a UUID is only unique per owner). Identifies the client in stamps.
     */
    public function getKey(): string;

    /**
     * The name the client gave itself; it sends it with every heartbeat.
     */
    public function getName(): string;

    /**
     * The name the application gave the client (RemoteClientManagerInterface::rename()), if any.
     */
    public function getLabel(): ?string;

    /**
     * The label, or the client's own name if it has none.
     */
    public function getDisplayName(): string;

    public function getSoftwareName(): ?string;

    public function getSoftwareVersion(): ?string;

    /**
     * @return list<string> the wire names of the messages the client handles
     */
    public function getCapabilities(): array;

    /**
     * @return array<mixed> free-form application data the client sent
     */
    public function getMetadata(): array;

    public function isApproved(): bool;

    public function getCreatedAt(): \DateTimeImmutable;

    public function getLastSeenAt(): ?\DateTimeImmutable;
}
