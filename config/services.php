<?php

declare(strict_types=1);

use RemoteMessenger\Client\RemoteClientManager;
use RemoteMessenger\Client\RemoteClientManagerInterface;
use RemoteMessenger\Command\ClientsCommand;
use RemoteMessenger\Command\SendCommand;
use RemoteMessenger\Controller\RemoteMessengerController;
use RemoteMessenger\Delivery\MessageDelivery;
use RemoteMessenger\EventListener\ProtocolSubscriber;
use RemoteMessenger\Message\RemoteMessageRegistry;
use RemoteMessenger\Message\RemoteMessageRegistryInterface;
use RemoteMessenger\Profiler\RemoteMessengerCollector;
use RemoteMessenger\Queue\DoctrineQueueStorage;
use RemoteMessenger\Queue\QueueStorageInterface;
use RemoteMessenger\Security\RemoteClientVoter;
use RemoteMessenger\Transport\RemoteMessengerTransportFactory;
use Symfony\Bridge\Doctrine\SchemaListener\MessengerTransportDoctrineSchemaListener;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\UidNormalizer;
use Symfony\Component\Serializer\Serializer;

use function Symfony\Component\DependencyInjection\Loader\Configurator\abstract_arg;
use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\iterator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private();

    $services->set(RemoteMessageRegistry::class)
        ->args(['$types' => []]); // filled by RemoteMessagePass
    $services->alias(RemoteMessageRegistryInterface::class, RemoteMessageRegistry::class)->public();

    $services->set(DoctrineQueueStorage::class)
        ->args([
            service('messenger.transport.doctrine.factory'),
            service('doctrine'),
            service('messenger.default_serializer'),
            param('remote_messenger.connection'),
            param('remote_messenger.redeliver_after_seconds'),
        ]);
    $services->alias(QueueStorageInterface::class, DoctrineQueueStorage::class);

    $services->set(RemoteClientManager::class)
        ->args([
            service('doctrine'),
            service(QueueStorageInterface::class),
            service('event_dispatcher'),
            service('clock'),
            param('remote_messenger.client_class'),
            param('remote_messenger.online_window_seconds'),
        ]);
    $services->alias(RemoteClientManagerInterface::class, RemoteClientManager::class)->public();

    // Message bodies on the wire: snake_case, independent of the application's serializer configuration
    $services->set('remote_messenger.serializer', Serializer::class)
        ->args([[
            inline_service(UidNormalizer::class),
            inline_service(DateTimeNormalizer::class),
            inline_service(BackedEnumNormalizer::class),
            inline_service(ArrayDenormalizer::class),
            inline_service(ObjectNormalizer::class)->args([
                '$classMetadataFactory' => service('remote_messenger.serializer.class_metadata_factory'),
                '$nameConverter' => inline_service(MetadataAwareNameConverter::class)->args([
                    service('remote_messenger.serializer.class_metadata_factory'),
                    inline_service(CamelCaseToSnakeCaseNameConverter::class),
                ]),
                '$propertyTypeExtractor' => service('property_info')->nullOnInvalid(),
            ]),
        ]]);
    $services->set('remote_messenger.serializer.class_metadata_factory', ClassMetadataFactory::class)
        ->args([inline_service(AttributeLoader::class)]);

    $services->set(MessageDelivery::class)
        ->args([
            service(QueueStorageInterface::class),
            service(RemoteMessageRegistryInterface::class),
            service('remote_messenger.serializer'),
            service('event_dispatcher'),
            service('clock'),
            service('messenger.retry_strategy_locator'),
            abstract_arg('failure senders by transport name, set by RemoteMessagePass'),
            service('logger')->nullOnInvalid(),
        ])
        ->tag('monolog.logger', ['channel' => 'remote_messenger']);

    $services->set(RemoteMessengerTransportFactory::class)
        ->args([
            service(RemoteClientManagerInterface::class),
            service(QueueStorageInterface::class),
            service(RemoteMessageRegistryInterface::class),
            service('security.token_storage'),
            service('security.authorization_checker'),
            service('clock'),
            service('event_dispatcher'),
            param('remote_messenger.default_ttl_seconds'),
        ])
        ->tag('messenger.transport_factory');

    $services->set(RemoteMessengerController::class)
        ->public()
        ->args([
            service(RemoteClientManager::class),
            service(MessageDelivery::class),
            service(RemoteMessageRegistryInterface::class),
            service('remote_messenger.serializer'),
            service('messenger.default_bus'),
            service('security.token_storage'),
            service('security.authorization_checker'),
            service('event_dispatcher'),
            param('remote_messenger.registration'),
            param('remote_messenger.long_poll_max_seconds'),
            param('remote_messenger.online_window_seconds'),
            param('remote_messenger.redeliver_after_seconds'),
            param('remote_messenger.max_body_bytes'),
            param('remote_messenger.max_metadata_bytes'),
        ])
        ->tag('controller.service_arguments');

    $services->set(ProtocolSubscriber::class)
        ->tag('kernel.event_subscriber');

    $services->set(RemoteClientVoter::class)
        ->tag('security.voter');

    $services->set(ClientsCommand::class)
        ->args([service(RemoteClientManagerInterface::class)])
        ->tag('console.command');
    $services->set(SendCommand::class)
        ->args([
            service(RemoteClientManagerInterface::class),
            service(RemoteMessageRegistryInterface::class),
            service('remote_messenger.serializer'),
            service('messenger.default_bus'),
        ])
        ->tag('console.command');

    // Removed by RemoteMessagePass unless the profiler is enabled
    $services->set(RemoteMessengerCollector::class)
        ->args([service(RemoteMessageRegistryInterface::class)])
        ->tag('data_collector', ['id' => 'remote_messenger', 'template' => RemoteMessengerCollector::getTemplate(), 'priority' => 200])
        ->tag('kernel.event_subscriber')
        ->tag('kernel.reset', ['method' => 'reset']);

    // Adds messenger_messages to the schema Doctrine generates, so migrations create it and never drop it
    $services->set('remote_messenger.schema_transport')
        ->class(Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport::class)
        ->factory([service(DoctrineQueueStorage::class), 'schemaTransport']);
    $services->set('remote_messenger.schema_listener', MessengerTransportDoctrineSchemaListener::class)
        ->args([iterator([service('remote_messenger.schema_transport')])])
        ->tag('doctrine.event_listener', ['event' => 'postGenerateSchema']);
};
