<?php

declare(strict_types=1);

use RemoteMessenger\Tests\TestApplication\Entity\User;
use RemoteMessenger\Tests\TestApplication\Security\TestTokenHandler;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('security', [
        'providers' => [
            'users' => ['entity' => ['class' => User::class, 'property' => 'username']],
        ],
        'firewalls' => [
            'remote_messenger' => [
                'pattern' => '^/remote-messenger/',
                'stateless' => true,
                'provider' => 'users',
                'access_token' => ['token_handler' => TestTokenHandler::class],
            ],
        ],
    ]);
};
