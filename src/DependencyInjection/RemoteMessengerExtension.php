<?php

declare(strict_types=1);

namespace RemoteMessenger\DependencyInjection;

use RemoteMessenger\Entity\RemoteClientInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

final class RemoteMessengerExtension extends Extension implements PrependExtensionInterface
{
    public const TAG_MESSAGE = 'remote_messenger.message';

    /**
     * Points the bundle's entities, which refer to RemoteClientInterface, to the application's client entity.
     */
    public function prepend(ContainerBuilder $container): void
    {
        foreach (array_reverse($container->getExtensionConfig($this->getAlias())) as $config) {
            if (\is_array($config) && isset($config['client_class'])) {
                $container->prependExtensionConfig('doctrine', ['orm' => ['resolve_target_entities' => [
                    RemoteClientInterface::class => $container->getParameterBag()->resolveValue($config['client_class']),
                ]]]);

                return;
            }
        }
    }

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
