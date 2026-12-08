<?php

declare(strict_types=1);

namespace RemoteMessenger\Security;

use RemoteMessenger\Entity\RemoteClientInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * The default rules: any user may run clients; only a client's owner may consume from it, send to it and
 * manage it. Add your own voters to grant more; replace this service to restrict it.
 *
 * @extends Voter<string, RemoteClientInterface>
 */
class RemoteClientVoter extends Voter
{
    /** May the user run this client (register it)? */
    public const REGISTER = 'REMOTE_CLIENT_REGISTER';
    /** May the user fetch and acknowledge for this client, and send messages as it? */
    public const CONSUME = 'REMOTE_CLIENT_CONSUME';
    /** May the user send messages to this client? */
    public const SEND = 'REMOTE_CLIENT_SEND';
    /** May the user approve, rename or delete this client? */
    public const MANAGE = 'REMOTE_CLIENT_MANAGE';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof RemoteClientInterface
            && \in_array($attribute, [self::REGISTER, self::CONSUME, self::SEND, self::MANAGE], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return null !== $user && $subject->isOwnedBy($user);
    }
}
