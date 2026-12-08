<?php

declare(strict_types=1);

namespace RemoteMessenger\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('remote_messenger');

        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('client_class')
                    ->info('Your entity class extending RemoteMessenger\Entity\AbstractRemoteClient')
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->scalarNode('connection')
                    ->info('The Doctrine DBAL connection that holds the client queues (table messenger_messages)')
                    ->defaultValue('default')
                    ->cannotBeEmpty()
                ->end()
                ->enumNode('registration')
                    ->info('"open": new clients are approved at once; "approval": they receive nothing until approved')
                    ->values(['open', 'approval'])
                    ->defaultValue('open')
                ->end()
                ->integerNode('long_poll_max_seconds')
                    ->info('The longest a fetch may wait for a message; 0 turns long polling off')
                    ->min(0)->max(300)
                    ->defaultValue(20)
                ->end()
                ->integerNode('online_window_seconds')
                    ->info('A client counts as online if it was seen within this many seconds')
                    ->min(1)
                    ->defaultValue(90)
                ->end()
                ->integerNode('redeliver_after_seconds')
                    ->info('A fetched message without ack, reject or extend is delivered again after this many seconds')
                    ->min(1)
                    ->defaultValue(120)
                ->end()
                ->integerNode('default_ttl_seconds')
                    ->info('Lifetime of a message without an ExpiresAfterStamp; null: never expires')
                    ->min(1)
                    ->defaultNull()
                ->end()
                ->integerNode('max_body_bytes')
                    ->min(1024)
                    ->defaultValue(65536)
                ->end()
                ->integerNode('max_metadata_bytes')
                    ->min(0)
                    ->defaultValue(16384)
                ->end()
            ->end();

        return $treeBuilder;
    }
}
