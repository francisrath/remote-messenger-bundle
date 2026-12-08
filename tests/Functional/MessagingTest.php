<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\Functional;

use RemoteMessenger\Event\MessageAcknowledgedEvent;
use RemoteMessenger\Event\MessageExpiredEvent;
use RemoteMessenger\Event\MessageFetchedEvent;
use RemoteMessenger\Event\MessageRejectedEvent;
use RemoteMessenger\Exception\RemoteMessengerException;
use RemoteMessenger\Stamp\ExpiresAfterStamp;
use RemoteMessenger\Stamp\ReplyToStamp;
use RemoteMessenger\Stamp\ToClientStamp;
use RemoteMessenger\Tests\TestApplication\Message\BinLocated;
use RemoteMessenger\Tests\TestApplication\Message\LocateBin;
use RemoteMessenger\Tests\TestApplication\Message\WeighLot;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class MessagingTest extends FunctionalTestCase
{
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
        self::assertSame(['found' => true], $acknowledged[0]->result);
        self::assertSame($id, $acknowledged[0]->getMessageId());
        self::assertInstanceOf(LocateBin::class, $acknowledged[0]->getMessage());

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

    public function testUnacknowledgedMessagesAreDeliveredAgain(): void
    {
        $client = $this->register();
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);
        $first = $this->fetch();

        // The Doctrine transport measures the reservation in real time (redeliver_after_seconds: 2)
        sleep(3);
        $again = $this->fetch();

        self::assertCount(1, $again);
        self::assertSame($first[0]['id'], $again[0]['id']);
        self::assertCount(2, $this->eventsOf(MessageFetchedEvent::class));
    }

    public function testExtendKeepsAMessageReserved(): void
    {
        $client = $this->register();
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);
        $id = $this->fetch()[0]['id'];

        sleep(1);
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$id.'/extend', []);
        $this->assertStatus(204);
        sleep(1);
        self::assertSame([], $this->fetch(), 'still reserved 2s after the fetch');

        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/999999/extend', []);
        $this->assertProblem(404, 'message-not-found');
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
        self::assertSame('No such bin', $rejected[0]->reason);
        self::assertFalse($rejected[0]->willRetry);
        self::assertSame(0, $this->clients()->countPending($client));

        $failed = $this->failureTransport()->getSent();
        self::assertCount(1, $failed);
        self::assertInstanceOf(LocateBin::class, $failed[0]->getMessage());
        self::assertSame('remote', $failed[0]->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
        self::assertSame('Rejected by remote client '.self::ALICE_CLIENT.': No such bin', $failed[0]->last(ErrorDetailsStamp::class)?->getExceptionMessage());
    }

    public function testRejectWithRetryQueuesTheMessageAgain(): void
    {
        $client = $this->register();
        $this->dispatch(new LocateBin(1), [new ToClientStamp($client)]);

        // max_retries: 2, delay: 0
        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            $messages = $this->fetch();
            self::assertCount(1, $messages);
            self::assertSame($attempt, $messages[0]['attempt']);
            $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages/'.$messages[0]['id'].'/reject', ['reason' => 'Printer busy', 'retry' => true]);
            $this->assertStatus(204);
        }

        self::assertSame([true, true, false], array_map(static fn (MessageRejectedEvent $e): bool => $e->willRetry, $this->eventsOf(MessageRejectedEvent::class)));
        self::assertCount(1, $this->failureTransport()->getSent(), 'only the final reject');
        self::assertSame([], $this->fetch());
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

    private function failureTransport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.failed');
        \assert($transport instanceof InMemoryTransport);

        return $transport;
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
        $this->register();

        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages', ['type' => 'bin_located', 'body' => ['bin_id' => 42, 'found' => true], 'in_reply_to' => '981']);
        $this->assertStatus(202);

        $handler = $this->binLocatedHandler();
        self::assertCount(1, $handler->handled);
        [$message, $from, $replyTo] = $handler->handled[0];
        self::assertEquals(new BinLocated(42, true), $message);
        self::assertSame(self::ALICE_CLIENT, $from->clientUuid);
        self::assertSame($this->clients()->find(self::ALICE_CLIENT, $this->user('alice')), $this->clients()->findByQueueName($from->queueName));
        self::assertSame('981', $replyTo?->messageId);
    }

    public function testOnlyInboundTypesAreAccepted(): void
    {
        $this->register();

        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages', ['type' => 'locate_bin', 'body' => ['bin_id' => 1]]);
        $this->assertProblem(422, 'unknown-message-type');
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages', ['type' => 'nonsense', 'body' => []]);
        $this->assertProblem(422, 'unknown-message-type');
        $this->api('POST', '/clients/'.self::ALICE_CLIENT.'/messages', ['type' => 'bin_located', 'body' => ['bin_id' => 'x']]);
        $this->assertProblem(422, 'invalid-body');
    }
}
