<?php

declare(strict_types=1);

namespace RemoteMessenger\Client;

use RemoteMessenger\Entity\RemoteClientInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Implement this on the repository of your client entity to list a user's clients with a query.
 *
 * Without it, RemoteClientManagerInterface::findByOwner() loads all clients and keeps those whose
 * isOwnedBy() returns true.
 */
interface RemoteClientRepositoryInterface
{
    /**
     * @return list<RemoteClientInterface>
     */
    public function findByOwner(UserInterface $owner): array;
}
