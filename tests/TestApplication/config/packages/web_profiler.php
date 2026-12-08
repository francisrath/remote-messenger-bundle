<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('web_profiler', ['toolbar' => false, 'intercept_redirects' => false]);
    $container->extension('twig', ['strict_variables' => true]);
};
