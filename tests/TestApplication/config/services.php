<?php

declare(strict_types=1);

use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->autowire()->autoconfigure();

    $services->load('RemoteMessenger\\Tests\\TestApplication\\', '../src/')
        ->exclude(['../src/Entity/', '../src/Kernel.php', '../src/Log/']);
    $services->get(RemoteMessenger\Tests\TestApplication\MessageHandler\BinLocatedHandler::class)->public();

    $services->set('logger', RemoteMessenger\Tests\TestApplication\Log\RecordingLogger::class)->public();
    $services->set('clock', MockClock::class)->args(['2026-12-08 12:00:00 UTC'])->public();
};
