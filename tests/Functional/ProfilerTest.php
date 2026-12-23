<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\Functional;

use RemoteMessenger\Profiler\RemoteMessengerCollector;

final class ProfilerTest extends FunctionalTestCase
{
    private const MESSAGE_ID = '0b7e7c1a-5d0e-4a86-9f0c-3f2f0d1c9a11';

    public function testIsRegisteredWithTheProfiler(): void
    {
        self::assertTrue(static::getContainer()->has(RemoteMessengerCollector::class));
    }

    public function testCollectsTheEndpointAndWhatHappened(): void
    {
        $this->browser->enableProfiler();
        $this->register();

        $collector = $this->collector();
        self::assertSame(['name' => 'register', 'client' => self::ALICE_CLIENT, 'status' => 200, 'problem' => null], $collector->getEndpoint());
        self::assertSame('registered', $collector->getRecords()[0]['action']);
        $this->assertPanelRenders();
    }

    public function testCollectsMessagesTheApplicationSends(): void
    {
        $this->register();
        $this->browser->enableProfiler();
        $this->browser->request('GET', '/test/send/'.self::ALICE_CLIENT);
        $this->assertStatus(200);

        $collector = $this->collector();
        self::assertNull($collector->getEndpoint());
        self::assertCount(1, $collector->getRecords());
        self::assertSame('queued', $collector->getRecords()[0]['action']);
        self::assertSame('locate_bin', $collector->getRecords()[0]['type']);
        self::assertSame(self::ALICE_CLIENT, $collector->getRecords()[0]['client']);
        self::assertSame('2026-12-08T12:01:00+00:00', $collector->getRecords()[0]['details']['expires_at']);
        $this->assertPanelRenders();
    }

    public function testCollectsFetchesProblemsAndInboundMessages(): void
    {
        $this->register();
        $this->browser->request('GET', '/test/send/'.self::ALICE_CLIENT);

        $this->browser->enableProfiler();
        $messageId = $this->fetch()[0]['id'];
        self::assertSame(['fetched'], array_column($this->collector()->getRecords(), 'action'));
        self::assertSame(1, $this->collector()->getRecords()[0]['details']['attempt']);

        $this->browser->enableProfiler();
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages', ['id' => self::MESSAGE_ID, 'type' => 'nonsense']);
        self::assertSame('unknown-message-type', $this->collector()->getEndpoint()['problem'] ?? null);
        $this->assertPanelRenders();

        $this->browser->enableProfiler();
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages', ['id' => self::MESSAGE_ID, 'type' => 'bin_located', 'body' => ['bin_id' => 42, 'found' => true], 'in_reply_to' => $messageId]);
        $records = $this->collector()->getRecords();
        self::assertSame(['received'], array_column($records, 'action'));
        self::assertSame('bin_located', $records[0]['type']);
        self::assertSame(self::MESSAGE_ID, $records[0]['id']);
        self::assertSame($messageId, $records[0]['details']['in_reply_to']);
        $this->assertPanelRenders();
    }

    public function testCollectsWhatBecameOfMessages(): void
    {
        $this->register();
        for ($i = 1; $i <= 4; ++$i) {
            $this->browser->request('GET', '/test/send/'.self::ALICE_CLIENT);
        }
        [$acknowledged, $rejected] = array_column($this->fetch(body: ['max_messages' => 2]), 'id');

        $this->browser->enableProfiler();
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$acknowledged.'/ack', ['result' => ['found' => true]]);
        self::assertSame([['acknowledged', ['result' => '{"found":true}']]], $this->actions());

        $this->browser->enableProfiler();
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$rejected.'/reject', ['reason' => 'No such bin']);
        self::assertSame([['rejected', ['reason' => 'No such bin', 'will_retry' => false]]], $this->actions());

        // One message uses up its three attempts, the other one is never fetched and expires
        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            $this->fetch(body: ['max_messages' => 1, 'holding' => []]);
        }
        $this->clock()->sleep(120);
        $this->browser->enableProfiler();
        $this->fetch(body: ['holding' => []]);
        self::assertSame([['failed', ['attempts' => 3]], ['expired', ['expires_at' => '2026-12-08T12:01:00+00:00']]], $this->actions());
        $this->assertPanelRenders();
    }

    /**
     * @return list<array{string, array<string, scalar|null>}>
     */
    private function actions(): array
    {
        return array_map(static fn (array $r): array => [$r['action'], $r['details']], $this->collector()->getRecords());
    }

    private function collector(): RemoteMessengerCollector
    {
        $profile = $this->browser->getProfile();
        self::assertInstanceOf(\Symfony\Component\HttpKernel\Profiler\Profile::class, $profile);
        $collector = $profile->getCollector('remote_messenger');
        self::assertInstanceOf(RemoteMessengerCollector::class, $collector);

        return $collector;
    }

    private function assertPanelRenders(): void
    {
        $profile = $this->browser->getProfile();
        self::assertInstanceOf(\Symfony\Component\HttpKernel\Profiler\Profile::class, $profile);
        $token = $profile->getToken();

        $this->browser->request('GET', '/_profiler/'.$token.'?panel=remote_messenger');
        $this->assertStatus(200);
        self::assertStringContainsString('Remote Messenger', (string) $this->browser->getResponse()->getContent());
        $this->browser->request('GET', '/_wdt/'.$token);
        $this->assertStatus(200);
    }
}
