<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\Functional;

use RemoteMessenger\Profiler\RemoteMessengerCollector;

final class ProfilerTest extends FunctionalTestCase
{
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
        $this->fetch();
        self::assertSame(['fetched'], array_column($this->collector()->getRecords(), 'action'));
        self::assertSame(1, $this->collector()->getRecords()[0]['details']['attempt']);

        $this->browser->enableProfiler();
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages', ['type' => 'nonsense']);
        self::assertSame('unknown-message-type', $this->collector()->getEndpoint()['problem'] ?? null);
        $this->assertPanelRenders();

        $this->browser->enableProfiler();
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages', ['type' => 'bin_located', 'body' => ['bin_id' => 42, 'found' => true], 'in_reply_to' => '5']);
        $records = $this->collector()->getRecords();
        self::assertSame(['received'], array_column($records, 'action'));
        self::assertSame('bin_located', $records[0]['type']);
        self::assertSame('5', $records[0]['details']['in_reply_to']);
        $this->assertPanelRenders();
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
