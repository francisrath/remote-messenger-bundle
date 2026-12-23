<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\Functional;

use RemoteMessenger\Exception\RemoteMessengerException;
use RemoteMessenger\Stamp\ToClientStamp;
use RemoteMessenger\Tests\TestApplication\Message\LocateBin;

final class ApprovalTest extends FunctionalTestCase
{
    protected static function environment(): string
    {
        return 'approval';
    }

    public function testTheProfilerCollectorNeedsTheProfiler(): void
    {
        self::assertFalse(static::getContainer()->has(\RemoteMessenger\Profiler\RemoteMessengerCollector::class));
    }

    public function testNewClientsWaitForApproval(): void
    {
        $response = $this->api('PUT', '/clients/'.self::ALICE_CLIENT, ['name' => 'Pi', 'capabilities' => ['locate_bin']]);
        $this->assertStatus(200);
        $this->assertMatchesSchema('register-response');
        self::assertSame(['uuid' => self::ALICE_CLIENT, 'approved' => false], $response['client'] ?? null);

        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/fetch');
        $this->assertProblem(409, 'client-not-approved');

        $client = $this->clients()->find(self::ALICE_CLIENT, $this->user('alice'));
        self::assertNotNull($client);
        try {
            $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);
            self::fail('Sending to an unapproved client must fail');
        } catch (RemoteMessengerException) {
        }

        $this->clients()->approve($client);
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);
        self::assertCount(1, $this->fetch());
    }
}
