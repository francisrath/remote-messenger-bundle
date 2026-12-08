<?php

declare(strict_types=1);

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->import('@RemoteMessengerBundle/config/routes.php')->prefix('/remote-messenger');
    $routes->import('@WebProfilerBundle/Resources/config/routing/profiler.php')->prefix('/_profiler');
    $routes->import('@WebProfilerBundle/Resources/config/routing/wdt.php')->prefix('/_wdt');
    $routes->add('test_send', '/test/send/{uuid}')->controller(RemoteMessenger\Tests\TestApplication\Controller\SendController::class);
};
