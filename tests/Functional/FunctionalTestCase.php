<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use RemoteMessenger\Tests\TestApplication\Entity\User;
use RemoteMessenger\Tests\TestApplication\Log\RecordingLogger;
use JsonSchema\Validator;
use RemoteMessenger\Client\RemoteClientManagerInterface;
use RemoteMessenger\Entity\RemoteClientInterface;
use RemoteMessenger\Message\MessageTrackerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

abstract class FunctionalTestCase extends WebTestCase
{
    public const ALICE_CLIENT = '3f6c2b1e-8a4d-4c1f-9b2e-7d5a6c4b3a21';
    public const BOB_CLIENT = '9a1b2c3d-4e5f-4a6b-8c7d-0e1f2a3b4c5d';

    protected KernelBrowser $browser;

    /** @var list<object> */
    protected array $events = [];

    protected function setUp(): void
    {
        $this->browser = static::createClient(['environment' => static::environment()]);
        $this->browser->disableReboot();

        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $connection->executeStatement('DELETE FROM remote_messages');
        $connection->executeStatement('DELETE FROM remote_received_messages');
        $connection->executeStatement('DELETE FROM remote_clients');
        $connection->executeStatement('DELETE FROM users');
        $connection->insert('users', ['username' => 'alice']);
        $connection->insert('users', ['username' => 'bob']);

        $dispatcher = static::getContainer()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        foreach (['ClientRegistered', 'ClientUpdated', 'MessageFetched', 'MessageAcknowledged', 'MessageRejected', 'MessageFailed', 'MessageExpired'] as $event) {
            $dispatcher->addListener('RemoteMessenger\\Event\\'.$event.'Event', function (object $event): void {
                $this->events[] = $event;
            });
        }
    }

    protected static function environment(): string
    {
        return 'test';
    }

    /**
     * @param array<mixed>|string|null $body
     * @param array<string, string> $headers
     *
     * @return array<mixed>|null the decoded JSON response
     */
    protected function api(string $method, string $path, array|string|null $body = null, ?string $user = 'alice', array $headers = []): ?array
    {
        $server = ['HTTP_REMOTE_MESSENGER_PROTOCOL' => '1', 'CONTENT_TYPE' => 'application/json'];
        if (null !== $user) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$user.'-token';
        }
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        if (\is_array($body)) {
            $body = json_encode($body, \JSON_THROW_ON_ERROR);
        }
        $this->browser->request($method, '/remote-messenger'.$path, server: $server, content: $body);

        $content = (string) $this->browser->getResponse()->getContent();
        if ('' === $content) {
            return null;
        }
        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($data));

        return $data;
    }

    protected function assertStatus(int $status): void
    {
        self::assertSame($status, $this->browser->getResponse()->getStatusCode(), (string) $this->browser->getResponse()->getContent());
    }

    /**
     * Checks the last response body against a JSON Schema in schema/.
     */
    protected function assertMatchesSchema(string $schema): void
    {
        $data = json_decode((string) $this->browser->getResponse()->getContent());
        $validator = new Validator();
        $validator->validate($data, (object) ['$ref' => 'file://'.\dirname(__DIR__, 2).'/schema/'.$schema.'.json']);
        self::assertTrue($validator->isValid(), $schema.': '.json_encode($validator->getErrors(), \JSON_PRETTY_PRINT));
    }

    protected function assertProblem(int $status, string $type): void
    {
        $this->assertStatus($status);
        self::assertSame('application/problem+json', $this->browser->getResponse()->headers->get('Content-Type'));
        $this->assertMatchesSchema('problem');
        $problem = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($problem);
        self::assertSame('urn:remote-messenger:error:'.$type, $problem['type']);
    }

    /**
     * @param list<string> $capabilities
     */
    protected function register(string $uuid = self::ALICE_CLIENT, string $user = 'alice', array $capabilities = ['locate_bin']): RemoteClientInterface
    {
        $this->api('PUT', '/clients/'.$uuid, ['name' => 'Workshop Pi', 'capabilities' => $capabilities], $user);
        $this->assertStatus(200);

        return $this->clients()->find($uuid, $this->user($user)) ?? throw new \LogicException('not registered');
    }

    protected function user(string $username): User
    {
        $user = $this->entityManager()->getRepository(User::class)->findOneBy(['username' => $username]);
        \assert($user instanceof User);

        return $user;
    }

    protected function entityManager(): EntityManagerInterface
    {
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        \assert($em instanceof EntityManagerInterface);

        return $em;
    }

    protected function logger(): RecordingLogger
    {
        $logger = static::getContainer()->get('logger');
        \assert($logger instanceof RecordingLogger);

        return $logger;
    }

    protected function clients(): RemoteClientManagerInterface
    {
        $manager = static::getContainer()->get(RemoteClientManagerInterface::class);
        \assert($manager instanceof RemoteClientManagerInterface);

        return $manager;
    }

    /**
     * @param list<\Symfony\Component\Messenger\Stamp\StampInterface> $stamps
     */
    protected function dispatch(object $message, array $stamps): Envelope
    {
        $bus = static::getContainer()->get('messenger.default_bus');
        \assert($bus instanceof MessageBusInterface);
        // Like a console command or worker: the token of the last request is gone
        $tokenStorage = static::getContainer()->get('security.token_storage');
        \assert($tokenStorage instanceof TokenStorageInterface);
        $tokenStorage->setToken(null);

        return $bus->dispatch($message, $stamps);
    }

    protected function tracker(): MessageTrackerInterface
    {
        $tracker = static::getContainer()->get(MessageTrackerInterface::class);
        \assert($tracker instanceof MessageTrackerInterface);

        return $tracker;
    }

    protected function clock(): MockClock
    {
        $clock = static::getContainer()->get('clock');
        \assert($clock instanceof MockClock);

        return $clock;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    protected function eventsOf(string $class): array
    {
        return array_values(array_filter($this->events, static fn (object $e): bool => $e instanceof $class));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<array{id: string, type: string, body: array<string, mixed>, created_at: string, expires_at: ?string, attempt: int, reply_to: ?string}>
     */
    protected function fetch(string $uuid = self::ALICE_CLIENT, string $user = 'alice', array $body = []): array
    {
        $response = $this->api('POST', '/clients/'.$uuid.'/fetch', $body, $user);
        $this->assertStatus(200);
        $this->assertMatchesSchema('fetch-response'); // guarantees the shape below
        \assert(\is_array($response));
        /** @var list<array{id: string, type: string, body: array<string, mixed>, created_at: string, expires_at: ?string, attempt: int, reply_to: ?string}> $messages */
        $messages = $response['messages'];

        return $messages;
    }

    protected static function messageId(Envelope $envelope): string
    {
        $id = $envelope->last(TransportMessageIdStamp::class)?->getId();
        \assert(\is_scalar($id));

        return (string) $id;
    }

    protected function binLocatedHandler(): \RemoteMessenger\Tests\TestApplication\MessageHandler\BinLocatedHandler
    {
        $handler = static::getContainer()->get(\RemoteMessenger\Tests\TestApplication\MessageHandler\BinLocatedHandler::class);
        \assert($handler instanceof \RemoteMessenger\Tests\TestApplication\MessageHandler\BinLocatedHandler);

        return $handler;
    }
}
