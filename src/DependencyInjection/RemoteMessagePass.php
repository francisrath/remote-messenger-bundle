<?php

declare(strict_types=1);

namespace RemoteMessenger\DependencyInjection;

use RemoteMessenger\Delivery\MessageDelivery;
use RemoteMessenger\Message\RemoteMessageRegistry;
use RemoteMessenger\Profiler\RemoteMessengerCollector;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * Collects the classes marked with #[AsRemoteMessage] into the message registry.
 */
final class RemoteMessagePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $types = [];
        foreach ($container->findTaggedResourceIds(RemoteMessengerExtension::TAG_MESSAGE) as $id => $tags) {
            $class = $container->getDefinition($id)->getClass() ?? $id;
            /** @var array{type: string, inbound: bool} $tag */
            foreach ($tags as $tag) {
                $type = $tag['type'];
                if (1 !== preg_match('/^[a-z][a-z0-9_.-]{0,99}$/', $type)) {
                    throw new InvalidArgumentException(\sprintf('The remote message type "%s" of "%s" is invalid: use lowercase letters, digits, "_", "." and "-", starting with a letter.', $type, $class));
                }
                if (isset($types[$type]) && $types[$type][0] !== $class) {
                    throw new InvalidArgumentException(\sprintf('The remote message type "%s" is used by both "%s" and "%s".', $type, $types[$type][0], $class));
                }
                $types[$type] = [$class, $tag['inbound']];
            }
        }

        $container->getDefinition(RemoteMessageRegistry::class)->setArgument('$types', $types);

        if (!$container->hasDefinition('profiler')) {
            $container->removeDefinition(RemoteMessengerCollector::class);
        }

        // Final rejects go to the failure transports Messenger's own failure listener uses
        $failureListener = 'messenger.failure.send_failed_message_to_failure_transport_listener';
        $container->getDefinition(MessageDelivery::class)->replaceArgument(6, $container->hasDefinition($failureListener)
            ? $container->getDefinition($failureListener)->getArgument(0)
            : new Definition(ServiceLocator::class, [[]]));
    }
}
