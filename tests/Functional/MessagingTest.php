<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\Functional;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use RemoteMessenger\Entity\RemoteMessage;
use RemoteMessenger\Event\MessageAcknowledgedEvent;
use RemoteMessenger\Event\MessageExpiredEvent;
use RemoteMessenger\Event\MessageFailedEvent;
use RemoteMessenger\Event\MessageFetchedEvent;
use RemoteMessenger\Event\MessageRejectedEvent;
use RemoteMessenger\Exception\RemoteMessengerException;
use RemoteMessenger\Message\MessageState;
use RemoteMessenger\Stamp\ExpiresAfterStamp;
use RemoteMessenger\Stamp\ReplyToStamp;
use RemoteMessenger\Stamp\ToClientStamp;
use RemoteMessenger\Tests\TestApplication\Message\BinLocated;
use RemoteMessenger\Tests\TestApplication\Message\LocateBin;
use RemoteMessenger\Tests\TestApplication\Message\WeighLot;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class MessagingTest extends FunctionalTestCase
{
    private const MESSAGE_ID = '0b7e7c1a-5d0e-4a86-9f0c-3f2f0d1c9a11';

    public function testDispatchFetchAcknowledge(): void
    {
        $client = $this->register();
        $envelope = $this->dispatch(new LocateBin(42, 'red'), [new ToClientStamp($client), new ExpiresAfterStamp(60), new ReplyToStamp('7')]);
        $id = self::messageId($envelope);
        self::assertNotSame('', $id);

        $messages = $this->fetch(body: ['wait_seconds' => 0, 'max_messages' => 10]);

        self::assertSame([[
            'id' => $id,
            'type' => 'locate_bin',
            'body' => ['bin_id' => 42, 'color' => 'red'],
            'created_at' => '2026-12-08T12:00:00Z',
            'expires_at' => '2026-12-08T12:01:00Z',
            'attempt' => 1,
            'reply_to' => '7',
        ]], $messages);
        self::assertSame([], $this->fetch(), 'a fetched message is reserved');
        self::assertCount(1, $this->eventsOf(MessageFetchedEvent::class));

        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$id.'/ack', ['result' => ['found' => true]]);
        $this->assertStatus(204);
        $acknowledged = $this->eventsOf(MessageAcknowledgedEvent::class);
        self::assertCount(1, $acknowledged);
        $message = $acknowledged[0]->message;
        self::assertSame($id, $message->getId());
        self::assertSame('locate_bin', $message->getType());
        self::assertSame(['bin_id' => 42, 'color' => 'red'], $message->getBody());
        self::assertSame(MessageState::Acknowledged, $message->getState());
        self::assertSame(['found' => true], $message->getResult());
        self::assertSame('2026-12-08T12:00:00+00:00', $message->getFinishedAt()?->format(\DATE_ATOM));

        // Acknowledging again changes nothing
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$id.'/ack');
        $this->assertStatus(204);
        self::assertCount(1, $this->eventsOf(MessageAcknowledgedEvent::class));
        self::assertSame(0, $this->clients()->countPending($client));
    }

    public function testToClientStampTakesAUuid(): void
    {
        $this->register();
        $this->dispatch(new LocateBin(1), [new ToClientStamp(strtoupper(self::ALICE_CLIENT))]);

        self::assertCount(1, $this->fetch());
    }

    public function testAmbiguousUuidIsRefused(): void
    {
        $this->register(self::ALICE_CLIENT, 'alice');
        $this->register(self::ALICE_CLIENT, 'bob');

        $this->expectException(RemoteMessengerException::class);
        $this->dispatch(new LocateBin(1), [new ToClientStamp(self::ALICE_CLIENT)]);
    }

    public function testMessageWithoutClientIsRefused(): void
    {
        $this->expectException(RemoteMessengerException::class);
        $this->dispatch(new LocateBin(1), []);
    }

    public function testMessageTheClientDoesntHandleIsRefused(): void
    {
        $client = $this->register(capabilities: ['locate_bin']);

        $this->expectException(RemoteMessengerException::class);
        $this->expectExceptionMessage('doesn\'t handle "weigh_lot"');
        $this->dispatch(new WeighLot(1), [new ToClientStamp($client)]);
    }

    public function testUsersCanOnlySendToClientsTheyMay(): void
    {
        $bobsClient = $this->register(self::BOB_CLIENT, 'bob');
        $tokenStorage = static::getContainer()->get('security.token_storage');
        \assert($tokenStorage instanceof TokenStorageInterface);
        $tokenStorage->setToken(new UsernamePasswordToken($this->user('alice'), 'main', ['ROLE_USER']));

        $bus = static::getContainer()->get('messenger.default_bus');
        \assert($bus instanceof \Symfony\Component\Messenger\MessageBusInterface);

        $this->expectException(AccessDeniedException::class);
        $bus->dispatch(new LocateBin(1), [new ToClientStamp($bobsClient)]);
    }

    public function testClientsOnlySeeTheirOwnQueue(): void
    {
        $alices = $this->register(self::ALICE_CLIENT, 'alice');
        $bobs = $this->register(self::ALICE_CLIENT, 'bob');
        $id = self::messageId($this->dispatch(new LocateBin(1), [new ToClientStamp($alices)]));
        $this->dispatch(new LocateBin(2), [new ToClientStamp($bobs)]);

        self::assertSame(['bin_id' => 2, 'color' => null], $this->fetch(self::ALICE_CLIENT, 'bob')[0]['body']);

        // Bob can't touch Alice's message, even with the same client UUID
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$id.'/ack', null, 'bob');
        $this->assertStatus(204);
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$id.'/reject', null, 'bob');
        $this->assertProblem(404, 'message-not-found');
        $this->api('POST', '/clients/'.self::BOB_CLIENT.'/fetch', null, 'alice');
        $this->assertProblem(404, 'client-not-found');

        self::assertSame(1, $this->clients()->countPending($alices));
        self::assertSame(['bin_id' => 1, 'color' => null], $this->fetch()[0]['body']);
    }

    public function testExpiredMessagesAreNeverDelivered(): void
    {
        $client = $this->register();
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client), new ExpiresAfterStamp(60)]);
        $this->dispatch(new LocateBin(2), [new ToClientStamp($client)]);
        $this->clock()->sleep(60);

        $messages = $this->fetch();

        self::assertCount(1, $messages);
        self::assertSame(2, $messages[0]['body']['bin_id'] ?? null);
        self::assertCount(1, $this->eventsOf(MessageExpiredEvent::class));
    }

    public function testMessagesExpireWhileTheClientIsOffline(): void
    {
        $client = $this->register();
        $id = self::messageId($this->dispatch(new LocateBin(1), [new ToClientStamp($client), new ExpiresAfterStamp(60)]));
        self::assertSame(MessageState::Queued, $this->state($id));

        $this->clock()->sleep(60);

        self::assertSame(MessageState::Expired, $this->state($id));
        self::assertSame(0, $this->clients()->countPending($client));
        self::assertCount(1, $this->eventsOf(MessageExpiredEvent::class), 'only once');
    }

    public function testAMessageInWorkDoesntExpire(): void
    {
        $client = $this->register();
        $id = self::messageId($this->dispatch(new LocateBin(1), [new ToClientStamp($client), new ExpiresAfterStamp(60)]));
        $this->fetch();
        $this->clock()->sleep(100);
        self::assertSame(MessageState::Delivered, $this->state($id), 'reserved for 120 s');

        $this->clock()->sleep(20);
        self::assertSame(MessageState::Expired, $this->state($id));

        // The client did the work after all: its late answer is the truth
        $this->ack($id);
        self::assertSame(MessageState::Acknowledged, $this->state($id));
    }

    public function testUnansweredMessagesAreDeliveredAgainUntilTheyFail(): void
    {
        $client = $this->register();
        $id = self::messageId($this->dispatch(new LocateBin(1), [new ToClientStamp($client)]));

        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            $messages = $this->fetch();
            self::assertCount(1, $messages);
            self::assertSame([$id, $attempt], [$messages[0]['id'], $messages[0]['attempt']]);
            $this->clock()->sleep(119);
            self::assertSame([], $this->fetch(), 'still reserved');
            $this->clock()->sleep(1);
        }

        self::assertSame([], $this->fetch(), 'max_attempts: 3');
        self::assertCount(3, $this->eventsOf(MessageFetchedEvent::class));
        self::assertCount(1, $this->eventsOf(MessageFailedEvent::class));
        self::assertSame(MessageState::Failed, $this->state($id));
    }

    public function testExtendKeepsAMessageReserved(): void
    {
        $client = $this->register();
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);
        $id = $this->fetch()[0]['id'];

        $this->clock()->sleep(100);
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$id.'/extend', []);
        $this->assertStatus(204);
        $this->clock()->sleep(100);
        self::assertSame([], $this->fetch(), 'still reserved 200 s after the fetch');

        $this->ack($id);
        foreach ([$id, '999999'] as $gone) {
            $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$gone.'/extend', []);
            $this->assertProblem(404, 'message-not-found');
        }
    }

    public function testFetchReleasesMessagesTheClientNoLongerHolds(): void
    {
        $client = $this->register();
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);
        $this->dispatch(new LocateBin(2), [new ToClientStamp($client)]);
        [$first, $second] = array_column($this->fetch(), 'id');

        self::assertSame([], $this->fetch(body: ['holding' => [$first, $second]]));

        $this->clock()->sleep(100);
        $again = $this->fetch(body: ['holding' => [$first]]);
        self::assertSame([[$second, 2]], array_map(static fn (array $m): array => [$m['id'], $m['attempt']], $again));

        $this->clock()->sleep(100);
        self::assertSame([], $this->fetch(), 'holding renewed the reservation of the first');

        // A client that restarted holds nothing
        self::assertSame([$first, $second], array_column($this->fetch(body: ['holding' => []]), 'id'));

        foreach (['x', [1], ['a' => 'b']] as $invalid) {
            $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/fetch', ['holding' => $invalid]);
            $this->assertProblem(422, 'invalid-body');
        }
    }

    public function testHoldingDoesntTouchOtherClients(): void
    {
        $this->register();
        $bobs = $this->register(self::BOB_CLIENT, 'bob');
        $this->dispatch(new LocateBin(1), [new ToClientStamp($bobs)]);
        $this->fetch(self::BOB_CLIENT, 'bob');

        $this->fetch(body: ['holding' => []]);

        self::assertSame([], $this->fetch(self::BOB_CLIENT, 'bob'));
    }

    public function testRejectWithoutRetryEndsTheMessage(): void
    {
        $client = $this->register();
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);
        $id = $this->fetch()[0]['id'];

        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$id.'/reject', ['reason' => 'No such bin', 'retry' => false]);
        $this->assertStatus(204);

        $rejected = $this->eventsOf(MessageRejectedEvent::class);
        self::assertCount(1, $rejected);
        self::assertSame('No such bin', $rejected[0]->message->getReason());
        self::assertFalse($rejected[0]->willRetry);
        self::assertSame(MessageState::Rejected, $this->state($id));
        self::assertSame(0, $this->clients()->countPending($client));

        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$id.'/reject', []);
        $this->assertProblem(404, 'message-not-found');
        $this->ack($id);
        self::assertSame(MessageState::Rejected, $this->state($id), 'a reject is final');
    }

    public function testRejectWithRetryDeliversTheSameMessageAgain(): void
    {
        $client = $this->register();
        $id = self::messageId($this->dispatch(new LocateBin(1), [new ToClientStamp($client)]));

        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            $messages = $this->fetch();
            self::assertCount(1, $messages);
            self::assertSame([$id, $attempt], [$messages[0]['id'], $messages[0]['attempt']]);
            $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$id.'/reject', ['reason' => 'Printer busy', 'retry' => true]);
            $this->assertStatus(204);
            self::assertSame([], $this->fetch(), 'retry_delay_seconds: 5');
            $this->clock()->sleep(5);
        }

        self::assertSame([true, true, false], array_map(static fn (MessageRejectedEvent $e): bool => $e->willRetry, $this->eventsOf(MessageRejectedEvent::class)));
        self::assertSame([], $this->fetch());
        self::assertSame(MessageState::Rejected, $this->state($id));
    }

    public function testAnAnswerIsntLostIfAListenerFails(): void
    {
        $client = $this->register();
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);
        $id = $this->fetch()[0]['id'];
        $calls = 0;
        $dispatcher = static::getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(MessageAcknowledgedEvent::class, static function () use (&$calls): void {
            if (1 === ++$calls) {
                throw new \RuntimeException('The application is out of order');
            }
        });

        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$id.'/ack', ['result' => ['found' => true]]);
        $this->assertProblem(500, 'server-error');
        self::assertSame(MessageState::Delivered, $this->state($id));

        $this->ack($id, ['found' => true]);
        self::assertSame(2, $calls);
        self::assertSame(['found' => true], $this->tracker()->find($id)?->getResult());
    }

    public function testMessagesTakePartInTheApplicationsTransaction(): void
    {
        $client = $this->register();
        $this->entityManager()->beginTransaction();
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);
        $this->entityManager()->rollback();

        self::assertSame([], $this->fetch());
    }

    public function testDispatchDoesntFlushTheApplicationsEntities(): void
    {
        $client = $this->register();
        $this->user('alice')->rename('not-saved-yet');
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);

        self::assertSame('alice', $this->entityManager()->getConnection()->fetchOne("SELECT username FROM users WHERE username <> 'bob'"));
    }

    public function testFinishedMessagesAreForgottenAfterAWhile(): void
    {
        $client = $this->register();
        $done = self::messageId($this->dispatch(new LocateBin(1), [new ToClientStamp($client)]));
        $this->fetch();
        $this->ack($done);
        $waiting = self::messageId($this->dispatch(new LocateBin(2), [new ToClientStamp($client)]));
        self::assertSame([$waiting, $done], array_map(static fn (RemoteMessage $m): string => $m->getId(), $this->tracker()->findRecent($client)));

        $this->clock()->sleep(604801);
        $this->register();

        self::assertNull($this->tracker()->find($done));
        self::assertSame([$waiting], array_column($this->fetch(), 'id'));
    }

    public function testDeletingTheOwnerDeletesTheMessages(): void
    {
        $client = $this->register();
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);
        $connection = $this->entityManager()->getConnection();
        if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $connection->executeStatement('PRAGMA foreign_keys = ON'); // off by default in SQLite
        }
        $connection->executeStatement("DELETE FROM users WHERE username = 'alice'");

        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM remote_messages'));
    }

    public function testRenamingTheOwnerKeepsTheClient(): void
    {
        $client = $this->register();
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);
        $this->entityManager()->getConnection()->executeStatement("UPDATE users SET username = 'alicia' WHERE username = 'alice'");
        $this->entityManager()->clear();

        self::assertCount(1, $this->fetch(self::ALICE_CLIENT, 'alicia'));
        self::assertCount(1, $this->clients()->findByOwner($this->user('alicia')));
    }

    private function state(string $id): ?MessageState
    {
        return $this->tracker()->find($id)?->getState();
    }

    /**
     * @param array<mixed> $result
     */
    private function ack(string $id, array $result = []): void
    {
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$id.'/ack', [] !== $result ? ['result' => $result] : []);
        $this->assertStatus(204);
    }

    public function testLongPollWaitsForMessages(): void
    {
        $this->register();
        $start = $this->clock()->now();

        self::assertSame([], $this->fetch(body: ['wait_seconds' => 60]));

        self::assertSame(20, $this->clock()->now()->getTimestamp() - $start->getTimestamp(), 'capped at long_poll_max_seconds');
    }

    public function testFetchHonoursMaxMessages(): void
    {
        $client = $this->register();
        for ($i = 1; $i <= 3; ++$i) {
            $this->dispatch(new LocateBin($i), [new ToClientStamp($client)]);
        }

        self::assertSame([1, 2], array_map(static fn (array $m): mixed => $m['body']['bin_id'] ?? null, $this->fetch(body: ['max_messages' => 2])));

        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/fetch', ['max_messages' => 0]);
        $this->assertProblem(422, 'invalid-body');
    }

    public function testDeletingAClientDropsItsQueue(): void
    {
        $client = $this->register();
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);
        $this->dispatch(new LocateBin(2), [new ToClientStamp($client)]);
        $this->fetch(body: ['max_messages' => 1]);

        $this->api('DELETE', '/clients/'.self::ALICE_CLIENT);
        $this->assertStatus(204);

        self::assertCount(2, $this->eventsOf(MessageExpiredEvent::class));
        $this->register();
        self::assertSame([], $this->fetch());
    }

    public function testClientsSendMessagesToTheApplication(): void
    {
        $client = $this->register();
        $this->dispatch(new LocateBin(42), [new ToClientStamp($client)]);
        $id = $this->fetch()[0]['id'];

        $this->send(['id' => strtoupper(self::MESSAGE_ID), 'type' => 'bin_located', 'body' => ['bin_id' => 42, 'found' => true], 'in_reply_to' => $id]);
        $this->assertStatus(202);

        $handler = $this->binLocatedHandler();
        self::assertCount(1, $handler->handled);
        [$message, $from, $replyTo] = $handler->handled[0];
        self::assertEquals(new BinLocated(42, true), $message);
        self::assertSame(self::ALICE_CLIENT, $from->clientUuid);
        self::assertSame(self::MESSAGE_ID, $from->messageId);
        self::assertSame($this->clients()->find(self::ALICE_CLIENT, $this->user('alice')), $this->clients()->findByKey($from->clientKey));
        self::assertSame($id, $replyTo?->messageId);
    }

    public function testARepeatedClientMessageIsHandledOnce(): void
    {
        $this->register();
        $this->register(self::BOB_CLIENT, 'bob');
        $message = ['id' => self::MESSAGE_ID, 'type' => 'bin_located', 'body' => ['bin_id' => 42, 'found' => true]];

        $this->send($message);
        $this->assertStatus(202);
        $this->send($message);
        $this->assertStatus(202);
        self::assertCount(1, $this->binLocatedHandler()->handled);

        // Ids are per client
        $this->api('POST', '/clients/'.self::BOB_CLIENT.'/messages', $message, 'bob');
        $this->assertStatus(202);
        self::assertCount(2, $this->binLocatedHandler()->handled);
    }

    public function testAClientMessageWhoseHandlerFailedCanBeRepeated(): void
    {
        $this->register();
        $message = ['id' => self::MESSAGE_ID, 'type' => 'bin_located', 'body' => ['bin_id' => 42, 'found' => true]];

        $this->binLocatedHandler()->fail = true;
        $this->send($message);
        $this->assertProblem(500, 'server-error');
        $this->binLocatedHandler()->fail = false;
        $this->send($message);
        $this->assertStatus(202);

        self::assertCount(1, $this->binLocatedHandler()->handled);
    }

    public function testClientsCanOnlyReplyToTheirOwnMessages(): void
    {
        $alices = $this->register();
        $bobs = $this->register(self::BOB_CLIENT, 'bob');
        $this->dispatch(new LocateBin(1), [new ToClientStamp($bobs)]);
        $bobsMessage = $this->fetch(self::BOB_CLIENT, 'bob')[0]['id'];
        $notFetched = self::messageId($this->dispatch(new LocateBin(1), [new ToClientStamp($alices)]));

        foreach ([$bobsMessage, $notFetched, 'nonsense'] as $id) {
            $this->send(['id' => self::MESSAGE_ID, 'type' => 'bin_located', 'body' => ['bin_id' => 1, 'found' => true], 'in_reply_to' => $id]);
            $this->assertProblem(422, 'unknown-in-reply-to');
        }
        self::assertSame([], $this->binLocatedHandler()->handled);
    }

    public function testOnlyInboundTypesAreAccepted(): void
    {
        $this->register();

        $this->send(['id' => self::MESSAGE_ID, 'type' => 'locate_bin', 'body' => ['bin_id' => 1]]);
        $this->assertProblem(422, 'unknown-message-type');
        $this->send(['id' => self::MESSAGE_ID, 'type' => 'nonsense', 'body' => []]);
        $this->assertProblem(422, 'unknown-message-type');
        $this->send(['id' => self::MESSAGE_ID, 'type' => 'bin_located', 'body' => ['bin_id' => 'x']]);
        $this->assertProblem(422, 'invalid-body');
        $this->send(['type' => 'bin_located', 'body' => ['bin_id' => 1, 'found' => true]]);
        $this->assertProblem(422, 'invalid-body');
    }

    /**
     * @param array<string, mixed> $message
     */
    private function send(array $message): void
    {
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages', $message);
    }
}
