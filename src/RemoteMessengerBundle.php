<?php

declare(strict_types=1);

namespace RemoteMessenger;

use RemoteMessenger\Attribute\AsRemoteMessage;
use RemoteMessenger\DependencyInjection\RemoteMessagePass;
use RemoteMessenger\DependencyInjection\RemoteMessengerExtension;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class RemoteMessengerBundle extends AbstractBundle
{
    public function getContainerExtension(): ExtensionInterface
    {
        return new RemoteMessengerExtension();
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // Message classes aren't services: the attribute marks them with a resource tag, collected by the pass
        $container->registerAttributeForAutoconfiguration(
            AsRemoteMessage::class,
            static function (ChildDefinition $definition, AsRemoteMessage $attribute): void {
                $definition->addResourceTag(RemoteMessengerExtension::TAG_MESSAGE, [
                    'type' => $attribute->type,
                    'inbound' => $attribute->inbound,
                ]);
            }
        );

        $container->addCompilerPass(new RemoteMessagePass());
    }
}
