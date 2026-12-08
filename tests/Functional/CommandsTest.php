<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class CommandsTest extends FunctionalTestCase
{
    public function testSendAndList(): void
    {
        $this->register();
        $application = new Application(static::$kernel ?? throw new \LogicException());

        $send = new CommandTester($application->find('remote-messenger:send'));
        $send->execute(['client' => self::ALICE_CLIENT, 'type' => 'locate_bin', 'body' => '{"bin_id": 7}', '--expires-after' => '30']);
        $send->assertCommandIsSuccessful();
        self::assertStringContainsString('Queued message', $send->getDisplay());

        $list = new CommandTester($application->find('remote-messenger:clients'));
        $list->execute([]);
        $list->assertCommandIsSuccessful();
        self::assertStringContainsString(self::ALICE_CLIENT, $list->getDisplay());
        self::assertStringContainsString('online', $list->getDisplay());

        $messages = $this->fetch();
        self::assertSame(['bin_id' => 7, 'color' => null], $messages[0]['body']);
        self::assertSame('2026-12-08T12:00:30Z', $messages[0]['expires_at']);

        $send->execute(['client' => self::ALICE_CLIENT, 'type' => 'nonsense']);
        self::assertSame(1, $send->getStatusCode());
    }
}
