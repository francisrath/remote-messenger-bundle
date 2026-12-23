<?php

declare(strict_types=1);

use RemoteMessenger\Tests\TestApplication\Entity\RemoteClient;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('remote_messenger', [
        'client_class' => RemoteClient::class,
        'long_poll_max_seconds' => 20,
        'redeliver_after_seconds' => 120,
        'max_attempts' => 3,
        'retry_delay_seconds' => 5,
        'max_body_bytes' => 4096,
        'max_metadata_bytes' => 1024,
    ]);
};
