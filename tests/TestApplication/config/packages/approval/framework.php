<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    // also checks that the bundle works without the profiler
    $container->extension('framework', ['profiler' => ['enabled' => false]]);
};
