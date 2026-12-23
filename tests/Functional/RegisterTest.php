<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\Functional;

use RemoteMessenger\Event\ClientRegisteredEvent;
use RemoteMessenger\Event\ClientUpdatedEvent;

final class RegisterTest extends FunctionalTestCase
{
    public function testRegisterCreatesAClient(): void
    {
        $response = $this->api('PUT', '/clients/'.strtoupper(self::ALICE_CLIENT), [
            'name' => 'Workshop Pi',
            'software' => ['name' => 'pdb-print', 'version' => '0.9.0'],
            'capabilities' => ['print_labels', 'locate_bin'],
            'metadata' => ['printers' => [['id' => 'ql810', 'online' => true]]],
            'unknown_field' => 'is ignored',
        ]);

        $this->assertStatus(200);
        $this->assertMatchesSchema('register-response');
        self::assertSame('1', $this->browser->getResponse()->headers->get('Remote-Messenger-Protocol'));
        self::assertSame(['uuid' => self::ALICE_CLIENT, 'approved' => true], $response['client'] ?? null);
        self::assertSame(['long_poll_max_seconds' => 20, 'suggested_interval_seconds' => 30, 'max_messages' => 100, 'redeliver_after_seconds' => 120], $response['fetch'] ?? null);

        $client = $this->clients()->find(self::ALICE_CLIENT, $this->user('alice'));
        self::assertNotNull($client);
        self::assertSame('Workshop Pi', $client->getName());
        self::assertSame('pdb-print', $client->getSoftwareName());
        self::assertSame('0.9.0', $client->getSoftwareVersion());
        self::assertSame(['print_labels', 'locate_bin'], $client->getCapabilities());
        self::assertSame(['printers' => [['id' => 'ql810', 'online' => true]]], $client->getMetadata());
        self::assertTrue($this->clients()->isOnline($client));
        self::assertCount(1, $this->eventsOf(ClientRegisteredEvent::class));
    }

    public function testRegisteringAgainUpdatesTheClient(): void
    {
        $this->register(capabilities: ['locate_bin']);
        $this->register(capabilities: ['locate_bin']);
        self::assertCount(0, $this->eventsOf(ClientUpdatedEvent::class), 'a heartbeat without changes');

        $this->register(capabilities: ['locate_bin', 'weigh_lot']);

        self::assertCount(1, $this->eventsOf(ClientRegisteredEvent::class));
        self::assertCount(1, $this->eventsOf(ClientUpdatedEvent::class));
        self::assertCount(1, $this->clients()->findAll());
    }

    public function testTheLabelSurvivesHeartbeats(): void
    {
        $this->clients()->rename($this->register(), 'Label printer in the workshop');
        $client = $this->register();
        self::assertSame('Label printer in the workshop', $client->getDisplayName());
        self::assertSame('Workshop Pi', $client->getName());

        $this->clients()->rename($client, null);
        self::assertSame('Workshop Pi', $client->getDisplayName());
    }

    public function testClientsOfDifferentUsersDontCollide(): void
    {
        $this->register(self::ALICE_CLIENT, 'alice');
        $this->register(self::ALICE_CLIENT, 'bob');

        self::assertCount(2, $this->clients()->findByUuid(self::ALICE_CLIENT));
        self::assertCount(1, $this->clients()->findByOwner($this->user('bob')));
    }

    public function testClientGoesOfflineAfterTheOnlineWindow(): void
    {
        $client = $this->register();
        $this->clock()->sleep(91);

        self::assertFalse($this->clients()->isOnline($client));
    }

    public function testRequiresTheProtocolHeader(): void
    {
        $this->browser->request('PUT', '/remote-messenger/clients/'.self::ALICE_CLIENT, server: ['HTTP_AUTHORIZATION' => 'Bearer alice-token'], content: '{}');
        $this->assertProblem(400, 'unsupported-protocol');

        $this->api('PUT', '/clients/'.self::ALICE_CLIENT, [], headers: ['Remote-Messenger-Protocol' => '2']);
        $this->assertProblem(400, 'unsupported-protocol');
    }

    public function testRequiresAUser(): void
    {
        $this->api('PUT', '/clients/'.self::ALICE_CLIENT, [], null);
        $this->assertProblem(401, 'unauthenticated');
    }

    public function testRejectsAnInvalidUuid(): void
    {
        $this->api('PUT', '/clients/not-a-uuid', []);
        $this->assertProblem(422, 'invalid-client-uuid');
    }

    public function testRejectsInvalidBodies(): void
    {
        foreach (['[1, 2]', '{"name": 5}', '{"capabilities": "locate_bin"}', '{"metadata": [1]}', '{"software": "x"}', 'not json'] as $body) {
            $this->api('PUT', '/clients/'.self::ALICE_CLIENT, $body);
            $this->assertProblem(422, 'invalid-body');
        }
    }

    public function testLimitsBodyAndMetadataSize(): void
    {
        $this->api('PUT', '/clients/'.self::ALICE_CLIENT, ['name' => str_repeat('x', 5000)]);
        $this->assertProblem(413, 'body-too-large');

        $this->api('PUT', '/clients/'.self::ALICE_CLIENT, ['metadata' => ['notes' => str_repeat('x', 2000)]]);
        $this->assertProblem(413, 'metadata-too-large');
    }

    public function testClientErrorsAreNotLoggedAsErrors(): void
    {
        $this->register();
        $this->browser->request('POST', '/remote-messenger/clients/'.self::ALICE_CLIENT.'/fetch', server: ['HTTP_AUTHORIZATION' => 'Bearer alice-token']);
        $this->assertProblem(400, 'unsupported-protocol');
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/fetch', [], null);
        $this->assertProblem(401, 'unauthenticated');
        $this->api('POST', '/clients/'.self::BOB_CLIENT.'/fetch');
        $this->assertProblem(404, 'client-not-found');
        $this->api('PUT', '/clients/'.self::ALICE_CLIENT, ['name' => str_repeat('x', 5000)]);
        $this->assertProblem(413, 'body-too-large');
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/fetch', ['max_messages' => 0]);
        $this->assertProblem(422, 'invalid-body');

        $errors = array_filter($this->logger()->records, static fn (array $r): bool => \in_array($r[0], ['error', 'critical', 'alert', 'emergency'], true));
        self::assertSame([], array_values($errors));
    }

    public function testUnregisterDeletesTheClient(): void
    {
        $this->register();
        $this->api('DELETE', '/clients/'.self::ALICE_CLIENT);
        $this->assertStatus(204);
        self::assertNull($this->clients()->find(self::ALICE_CLIENT, $this->user('alice')));

        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/fetch');
        $this->assertProblem(404, 'client-not-found');
    }
}
