<?php

declare(strict_types=1);

namespace RemoteMessenger\Controller;

use Psr\EventDispatcher\EventDispatcherInterface;
use RemoteMessenger\Client\RemoteClientManager;
use RemoteMessenger\Delivery\MessageDelivery;
use RemoteMessenger\Entity\AbstractRemoteClient;
use RemoteMessenger\Entity\RemoteClientInterface;
use RemoteMessenger\Event\MessageReceivedEvent;
use RemoteMessenger\Exception\ProblemException;
use RemoteMessenger\Message\RemoteMessageRegistryInterface;
use RemoteMessenger\Security\RemoteClientVoter;
use RemoteMessenger\Stamp\FromClientStamp;
use RemoteMessenger\Stamp\ReplyToStamp;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandlerArgumentsStamp;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The HTTP endpoints of the wire protocol (see README.md, "Wire protocol").
 *
 * @internal
 */
final class RemoteMessengerController
{
    public function __construct(
        private readonly RemoteClientManager $clients,
        private readonly MessageDelivery $delivery,
        private readonly RemoteMessageRegistryInterface $registry,
        private readonly DenormalizerInterface $denormalizer,
        private readonly MessageBusInterface $bus,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly EventDispatcherInterface $events,
        private readonly string $registration,
        private readonly int $longPollMaxSeconds,
        private readonly int $onlineWindowSeconds,
        private readonly int $redeliverAfterSeconds,
        private readonly int $maxBodyBytes,
        private readonly int $maxMetadataBytes,
    ) {
    }

    public function register(Request $request, string $uuid): Response
    {
        return $this->answer(fn (): Response => $this->doRegister($request, $uuid));
    }

    public function fetch(Request $request, string $uuid): Response
    {
        return $this->answer(fn (): Response => $this->doFetch($request, $uuid));
    }

    public function acknowledge(Request $request, string $uuid, string $id): Response
    {
        return $this->answer(fn (): Response => $this->doAcknowledge($request, $uuid, $id));
    }

    public function reject(Request $request, string $uuid, string $id): Response
    {
        return $this->answer(fn (): Response => $this->doReject($request, $uuid, $id));
    }

    public function extend(Request $request, string $uuid, string $id): Response
    {
        return $this->answer(fn (): Response => $this->doExtend($request, $uuid, $id));
    }

    public function send(Request $request, string $uuid): Response
    {
        return $this->answer(fn (): Response => $this->doSend($request, $uuid));
    }

    public function unregister(Request $request, string $uuid): Response
    {
        return $this->answer(fn (): Response => $this->doUnregister($request, $uuid));
    }

    /**
     * @param \Closure(): Response $action
     */
    private function answer(\Closure $action): Response
    {
        try {
            return $action();
        } catch (ProblemException $problem) {
            return $problem->toResponse();
        }
    }

    private function doRegister(Request $request, string $uuid): JsonResponse
    {
        $owner = $this->user();
        if (!Uuid::isValid($uuid)) {
            throw new ProblemException(422, 'invalid-client-uuid', 'Invalid client UUID', 'The client id in the path must be a UUID.');
        }
        $body = $this->body($request);

        $name = self::string($body, 'name', 255) ?? '';
        $software = $body['software'] ?? null;
        if (null !== $software && !\is_array($software)) {
            throw ProblemException::invalidBody('"software" must be an object.');
        }
        $softwareName = null !== $software ? self::string($software, 'name', 100) : null;
        $softwareVersion = null !== $software ? self::string($software, 'version', 50) : null;
        $capabilities = [];
        $sentCapabilities = $body['capabilities'] ?? [];
        if (!\is_array($sentCapabilities) || !array_is_list($sentCapabilities) || \count($sentCapabilities) > 100) {
            throw ProblemException::invalidBody('"capabilities" must be a list of at most 100 message types.');
        }
        foreach ($sentCapabilities as $capability) {
            if (!\is_string($capability) || '' === $capability || \strlen($capability) > 100) {
                throw ProblemException::invalidBody('"capabilities" must hold message types (strings of 1 to 100 characters).');
            }
            if (!\in_array($capability, $capabilities, true)) {
                $capabilities[] = $capability;
            }
        }
        $metadata = $body['metadata'] ?? [];
        if (!\is_array($metadata) || ([] !== $metadata && array_is_list($metadata))) {
            throw ProblemException::invalidBody('"metadata" must be an object.');
        }
        if (\strlen(json_encode($metadata, \JSON_THROW_ON_ERROR)) > $this->maxMetadataBytes) {
            throw new ProblemException(413, 'metadata-too-large', 'Metadata too large', \sprintf('"metadata" may hold at most %d bytes of JSON.', $this->maxMetadataBytes));
        }

        $client = $this->clients->register(
            $uuid,
            $owner,
            'open' === $this->registration,
            $name,
            $softwareName,
            $softwareVersion,
            $capabilities,
            $metadata,
            function (AbstractRemoteClient $client): void {
                $this->denyUnlessGranted(RemoteClientVoter::REGISTER, $client);
            },
        );

        return new JsonResponse([
            'client' => ['uuid' => $client->getUuid(), 'approved' => $client->isApproved()],
            'fetch' => [
                'long_poll_max_seconds' => $this->longPollMaxSeconds,
                'suggested_interval_seconds' => max(1, intdiv($this->onlineWindowSeconds, 3)),
                'max_messages' => MessageDelivery::MAX_MESSAGES_PER_FETCH,
                'redeliver_after_seconds' => $this->redeliverAfterSeconds,
            ],
            'heartbeat_seconds' => max(1, intdiv($this->onlineWindowSeconds * 2, 3)),
        ]);
    }

    private function doFetch(Request $request, string $uuid): JsonResponse
    {
        $client = $this->consumingClient($uuid);
        $body = $this->body($request);
        $wait = self::int($body, 'wait_seconds', 0, 3600) ?? 0;
        $holding = self::ids($body, 'holding');
        $max = self::int($body, 'max_messages', 1, MessageDelivery::MAX_MESSAGES_PER_FETCH) ?? 10;

        $this->clients->markSeen($client);
        $this->requireApproved($client);

        return new JsonResponse([
            'messages' => $this->delivery->fetch($client, min($wait, $this->longPollMaxSeconds), $max, $holding),
        ]);
    }

    private function doAcknowledge(Request $request, string $uuid, string $id): Response
    {
        $client = $this->consumingClient($uuid);
        $body = $this->body($request);
        $result = $body['result'] ?? null;
        if (null !== $result && !\is_array($result)) {
            throw ProblemException::invalidBody('"result" must be an object.');
        }

        $this->delivery->acknowledge($client, $id, $result);

        return new Response(null, 204);
    }

    private function doReject(Request $request, string $uuid, string $id): Response
    {
        $client = $this->consumingClient($uuid);
        $body = $this->body($request);
        $reason = self::string($body, 'reason', 1000);
        $retry = $body['retry'] ?? false;
        if (!\is_bool($retry)) {
            throw ProblemException::invalidBody('"retry" must be a boolean.');
        }

        if (!$this->delivery->reject($client, $id, $reason, $retry)) {
            throw self::messageNotFound();
        }

        return new Response(null, 204);
    }

    private function doExtend(Request $request, string $uuid, string $id): Response
    {
        $client = $this->consumingClient($uuid);
        $this->body($request);

        if (!$this->delivery->extend($client, $id)) {
            throw self::messageNotFound();
        }

        return new Response(null, 204);
    }

    private function doSend(Request $request, string $uuid): Response
    {
        $client = $this->consumingClient($uuid);
        $body = $this->body($request);
        $this->requireApproved($client);

        $id = $body['id'] ?? null;
        if (!\is_string($id) || !Uuid::isValid($id)) {
            throw ProblemException::invalidBody('"id" must be a UUID the client generates for each message.');
        }
        $id = strtolower($id);
        $type = self::string($body, 'type', 100) ?? throw ProblemException::invalidBody('"type" is required.');
        $class = $this->registry->getClass($type);
        if (null === $class || !$this->registry->isInbound($type)) {
            throw new ProblemException(422, 'unknown-message-type', 'Unknown message type', \sprintf('The application accepts no "%s" messages from clients.', $type));
        }
        $messageBody = $body['body'] ?? [];
        if (!\is_array($messageBody)) {
            throw ProblemException::invalidBody('"body" must be an object.');
        }
        $inReplyTo = self::string($body, 'in_reply_to', 100);
        if (null !== $inReplyTo && !$this->delivery->wasDelivered($client, $inReplyTo)) {
            throw new ProblemException(422, 'unknown-in-reply-to', 'Unknown message in "in_reply_to"', 'This client was never given a message with this id, or it was finished too long ago.');
        }

        try {
            $message = $this->denormalizer->denormalize($messageBody, $class, 'json');
        } catch (SerializerException $e) {
            throw ProblemException::invalidBody(\sprintf('The body doesn\'t fit a "%s" message: %s', $type, $e->getMessage()));
        }
        \assert(\is_object($message));

        $from = new FromClientStamp($client->getUuid(), $client->getKey(), $id);
        $replyTo = null !== $inReplyTo ? new ReplyToStamp($inReplyTo) : null;
        $stamps = [$from, new HandlerArgumentsStamp([$from, $replyTo])];
        if (null !== $replyTo) {
            $stamps[] = $replyTo;
        }
        $this->delivery->receiveOnce($client, $id, function () use ($client, $message, $stamps): void {
            $envelope = $this->bus->dispatch($message, $stamps);
            $this->events->dispatch(new MessageReceivedEvent($client, $envelope));
        });
        $this->clients->markSeen($client);

        return new Response(null, 202);
    }

    private function doUnregister(Request $request, string $uuid): Response
    {
        $client = $this->consumingClient($uuid);
        $this->clients->delete($client);

        return new Response(null, 204);
    }

    private function user(): UserInterface
    {
        return $this->tokenStorage->getToken()?->getUser()
            ?? throw new ProblemException(401, 'unauthenticated', 'Unauthorized', 'The request carries no valid credentials.');
    }

    private function consumingClient(string $uuid): RemoteClientInterface
    {
        $owner = $this->user();
        $client = Uuid::isValid($uuid) ? $this->clients->find($uuid, $owner) : null;
        if (null === $client) {
            throw ProblemException::clientNotFound();
        }
        $this->denyUnlessGranted(RemoteClientVoter::CONSUME, $client);

        return $client;
    }

    private function denyUnlessGranted(string $attribute, RemoteClientInterface $client): void
    {
        if (!$this->authorizationChecker->isGranted($attribute, $client)) {
            throw new ProblemException(403, 'forbidden', 'Forbidden', 'You lack the permission for this client.');
        }
    }

    private function requireApproved(RemoteClientInterface $client): void
    {
        if (!$client->isApproved()) {
            throw new ProblemException(409, 'client-not-approved', 'Client not approved', 'An administrator has to approve the client first; keep sending heartbeats.');
        }
    }

    /**
     * @return array<mixed>
     */
    private function body(Request $request): array
    {
        $content = $request->getContent();
        if (\strlen($content) > $this->maxBodyBytes) {
            throw new ProblemException(413, 'body-too-large', 'Body too large', \sprintf('Request bodies may hold at most %d bytes.', $this->maxBodyBytes));
        }
        if ('' === trim($content)) {
            return [];
        }

        try {
            $data = json_decode($content, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw ProblemException::invalidBody('The body is not valid JSON: '.$e->getMessage());
        }
        if (!\is_array($data) || ([] !== $data && array_is_list($data))) {
            throw ProblemException::invalidBody('The body must be a JSON object.');
        }

        return $data;
    }

    /**
     * @param array<mixed> $data
     */
    private static function string(array $data, string $key, int $maxLength): ?string
    {
        $value = $data[$key] ?? null;
        if (null !== $value && (!\is_string($value) || mb_strlen($value) > $maxLength)) {
            throw ProblemException::invalidBody(\sprintf('"%s" must be a string of at most %d characters.', $key, $maxLength));
        }

        return $value;
    }

    /**
     * @param array<mixed> $data
     */
    private static function int(array $data, string $key, int $min, int $max): ?int
    {
        $value = $data[$key] ?? null;
        if (null !== $value && (!\is_int($value) || $value < $min || $value > $max)) {
            throw ProblemException::invalidBody(\sprintf('"%s" must be an integer from %d to %d.', $key, $min, $max));
        }

        return $value;
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<string>|null
     */
    private static function ids(array $data, string $key): ?array
    {
        $value = $data[$key] ?? null;
        if (null === $value) {
            return null;
        }
        if (!\is_array($value) || !array_is_list($value) || \count($value) > 1000) {
            throw ProblemException::invalidBody(\sprintf('"%s" must be a list of at most 1000 message ids.', $key));
        }
        $ids = [];
        foreach ($value as $id) {
            if (!\is_string($id)) {
                throw ProblemException::invalidBody(\sprintf('"%s" must hold message ids (strings).', $key));
            }
            $ids[] = $id;
        }

        return $ids;
    }

    private static function messageNotFound(): ProblemException
    {
        return new ProblemException(404, 'message-not-found', 'Unknown message', 'The client has no unfinished message with this id: forget it.');
    }
}
