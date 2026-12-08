<?php

declare(strict_types=1);
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->parameters()->set('env(DATABASE_URL)', 'sqlite:///%kernel.project_dir%/var/test.db');

    $container->extension('doctrine', [
        'dbal' => ['url' => '%env(resolve:DATABASE_URL)%'],
        'orm' => [
            'mappings' => [
                'RemoteMessengerBundle' => ['type' => 'attribute'],
                'TestApplication' => [
                    'type' => 'attribute',
                    'is_bundle' => false,
                    'dir' => '%kernel.project_dir%/src/Entity',
                    'prefix' => 'RemoteMessenger\Tests\TestApplication\Entity',
                ],
            ],
        ],
    ]);
};
