<?php

declare(strict_types=1);

namespace RemoteMessenger\Profiler;

use RemoteMessenger\Event\AbstractMessageEvent;
use RemoteMessenger\Event\ClientRegisteredEvent;
use RemoteMessenger\Event\ClientUpdatedEvent;
use RemoteMessenger\Event\MessageAcknowledgedEvent;
use RemoteMessenger\Event\MessageExpiredEvent;
use RemoteMessenger\Event\MessageFailedEvent;
use RemoteMessenger\Event\MessageFetchedEvent;
use RemoteMessenger\Event\MessageQueuedEvent;
use RemoteMessenger\Event\MessageReceivedEvent;
use RemoteMessenger\Event\MessageRejectedEvent;
use RemoteMessenger\EventListener\ProtocolSubscriber;
use RemoteMessenger\Exception\ProblemException;
use RemoteMessenger\Message\RemoteMessageRegistryInterface;
use RemoteMessenger\Stamp\FromClientStamp;
use RemoteMessenger\Stamp\ReplyToStamp;
use Symfony\Bundle\FrameworkBundle\DataCollector\AbstractDataCollector;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shows in the web profiler what Remote Messenger did during a request. Registered only with the profiler.
 *
 * @internal
 */
final class RemoteMessengerCollector extends AbstractDataCollector implements EventSubscriberInterface
{
    /** @var list<array{action: string, direction: string, client: string, client_name: string, type: ?string, id: ?string, details: array<string, scalar|null>}> */
    private array $records = [];

    public function __construct(private readonly RemoteMessageRegistryInterface $registry)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            MessageQueuedEvent::class => 'onMessageEvent',
            MessageFetchedEvent::class => 'onMessageEvent',
            MessageAcknowledgedEvent::class => 'onMessageEvent',
            MessageRejectedEvent::class => 'onMessageEvent',
            MessageFailedEvent::class => 'onMessageEvent',
            MessageExpiredEvent::class => 'onMessageEvent',
            MessageReceivedEvent::class => 'onMessageReceived',
            ClientRegisteredEvent::class => 'onClientEvent',
            ClientUpdatedEvent::class => 'onClientEvent',
        ];
    }

    public function onMessageEvent(AbstractMessageEvent $event): void
    {
        $message = $event->message;
        [$action, $details] = match (true) {
            $event instanceof MessageQueuedEvent => ['queued', ['expires_at' => $message->getExpiresAt()?->format(\DateTimeInterface::RFC3339), 'reply_to' => $message->getReplyTo()]],
            $event instanceof MessageFetchedEvent => ['fetched', ['attempt' => $message->getAttempts()]],
            $event instanceof MessageAcknowledgedEvent => ['acknowledged', ['result' => null !== $message->getResult() ? json_encode((object) $message->getResult(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) : null]],
            $event instanceof MessageRejectedEvent => ['rejected', ['reason' => $message->getReason(), 'will_retry' => $event->willRetry]],
            $event instanceof MessageFailedEvent => ['failed', ['attempts' => $message->getAttempts()]],
            default => ['expired', ['expires_at' => $message->getExpiresAt()?->format(\DateTimeInterface::RFC3339)]],
        };
        $this->records[] = [
            'action' => $action,
            'direction' => 'to client',
            'client' => $event->client->getUuid(),
            'client_name' => $event->client->getDisplayName(),
            'type' => $message->getType(),
            'id' => $message->getId(),
            'details' => $details,
        ];
    }

    public function onMessageReceived(MessageReceivedEvent $event): void
    {
        $this->records[] = [
            'action' => 'received',
            'direction' => 'from client',
            'client' => $event->client->getUuid(),
            'client_name' => $event->client->getDisplayName(),
            'type' => $this->registry->getType($event->envelope->getMessage()::class),
            'id' => $event->envelope->last(FromClientStamp::class)?->messageId,
            'details' => ['in_reply_to' => $event->envelope->last(ReplyToStamp::class)?->messageId],
        ];
    }

    public function onClientEvent(ClientRegisteredEvent|ClientUpdatedEvent $event): void
    {
        $this->records[] = [
            'action' => $event instanceof ClientRegisteredEvent ? 'registered' : 'updated',
            'direction' => '',
            'client' => $event->client->getUuid(),
            'client_name' => $event->client->getDisplayName(),
            'type' => null,
            'id' => null,
            'details' => ['approved' => $event->client->isApproved()],
        ];
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        $endpoint = null;
        if (true === $request->attributes->get(ProtocolSubscriber::ROUTE_ATTRIBUTE)) {
            $problem = 'application/problem+json' === $response->headers->get('Content-Type')
                ? json_decode((string) $response->getContent(), true)
                : null;
            $type = \is_array($problem) && \is_string($problem['type'] ?? null) ? $problem['type'] : null;
            $route = $request->attributes->get('_route');
            $client = $request->attributes->get('uuid');
            $endpoint = [
                'name' => \is_string($route) ? str_replace('remote_messenger_', '', $route) : '?',
                'client' => \is_string($client) ? $client : null,
                'status' => $response->getStatusCode(),
                'problem' => null !== $type ? str_replace(ProblemException::TYPE_PREFIX, '', $type) : null,
            ];
        }

        $this->data = ['endpoint' => $endpoint, 'records' => $this->records];
    }

    public function reset(): void
    {
        parent::reset();
        $this->records = [];
    }

    public function getName(): string
    {
        return 'remote_messenger';
    }

    public static function getTemplate(): string
    {
        return '@RemoteMessenger/profiler/remote_messenger.html.twig';
    }

    /**
     * @return array{name: string, client: ?string, status: int, problem: ?string}|null the endpoint this request called
     */
    public function getEndpoint(): ?array
    {
        /** @var array{name: string, client: ?string, status: int, problem: ?string}|null */
        return $this->data['endpoint'] ?? null;
    }

    /**
     * @return list<array{action: string, direction: string, client: string, client_name: string, type: ?string, id: ?string, details: array<string, scalar|null>}>
     */
    public function getRecords(): array
    {
        /** @var list<array{action: string, direction: string, client: string, client_name: string, type: ?string, id: ?string, details: array<string, scalar|null>}> */
        return $this->data['records'] ?? [];
    }
}
