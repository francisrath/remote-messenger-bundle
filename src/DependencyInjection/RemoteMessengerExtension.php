<?php

declare(strict_types=1);

namespace RemoteMessenger\DependencyInjection;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

final class RemoteMessengerExtension extends Extension
{
    public const TAG_MESSAGE = 'remote_messenger.message';

    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__.'/../../config'));
        $loader->load('services.php');

        /** @var array<string, string|int|null> $config */
        $config = $this->processConfiguration(new Configuration(), $configs);

        foreach ($config as $key => $value) {
            $container->setParameter('remote_messenger.'.$key, $value);
        }
    }

    public function getAlias(): string
    {
        return 'remote_messenger';
    }
}
