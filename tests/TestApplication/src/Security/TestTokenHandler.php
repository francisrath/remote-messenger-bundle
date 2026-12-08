<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\TestApplication\Security;

use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * The token "<user>-token" logs in as <user>.
 */
final class TestTokenHandler implements AccessTokenHandlerInterface
{
    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        if (!str_ends_with($accessToken, '-token')) {
            throw new BadCredentialsException('Invalid token.');
        }

        return new UserBadge(substr($accessToken, 0, -6));
    }
}
