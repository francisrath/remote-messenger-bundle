<?php

declare(strict_types=1);

use RemoteMessenger\Tests\TestApplication\Message\LocateBin;
use RemoteMessenger\Tests\TestApplication\Message\WeighLot;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'secret' => 'test',
        'test' => true,
        'http_method_override' => false,
        'handle_all_throwables' => true,
        'php_errors' => ['log' => true],
        'property_info' => ['enabled' => true],
        'profiler' => ['enabled' => true, 'collect' => false],
        'messenger' => [
            'failure_transport' => 'failed',
            'transports' => [
                'failed' => 'in-memory://',
                'remote' => [
                    'dsn' => 'remote-messenger://',
                    'retry_strategy' => ['max_retries' => 2, 'delay' => 0],
                ],
            ],
            'routing' => [
                LocateBin::class => 'remote',
                WeighLot::class => 'remote',
            ],
        ],
    ]);
};
