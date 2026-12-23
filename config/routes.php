<?php

declare(strict_types=1);

use RemoteMessenger\Controller\RemoteMessengerController;
use RemoteMessenger\EventListener\ProtocolSubscriber;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * Import with a prefix, e.g. /remote-messenger; the endpoints then live under /remote-messenger/clients.
 * The protocol version is in the Remote-Messenger-Protocol header, not in the path.
 */
return static function (RoutingConfigurator $routes): void {
    $client = '/clients/{uuid}';
    $endpoints = [
        'register' => ['PUT', $client, 'register'],
        'unregister' => ['DELETE', $client, 'unregister'],
        'fetch' => ['POST', $client.'/fetch', 'fetch'],
        'send' => ['POST', $client.'/messages', 'send'],
        'ack' => ['POST', $client.'/messages/{id}/ack', 'acknowledge'],
        'reject' => ['POST', $client.'/messages/{id}/reject', 'reject'],
        'extend' => ['POST', $client.'/messages/{id}/extend', 'extend'],
    ];

    foreach ($endpoints as $name => [$method, $path, $action]) {
        $routes->add('remote_messenger_'.$name, $path)
            ->methods([$method])
            ->controller([RemoteMessengerController::class, $action])
            ->defaults([ProtocolSubscriber::ROUTE_ATTRIBUTE => true, '_format' => 'json']);
    }
};
