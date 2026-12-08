<?php

declare(strict_types=1);

namespace RemoteMessenger\Exception;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * An expected client error, answered as RFC 9457 problem details with a stable type,
 * "urn:remote-messenger:error:<type>".
 *
 * The endpoints turn it into a response themselves, so it never reaches the kernel's exception handling
 * (which would log every client error at error level).
 *
 * @internal
 */
final class ProblemException extends \RuntimeException
{
    public const TYPE_PREFIX = 'urn:remote-messenger:error:';

    public function __construct(
        public readonly int $status,
        public readonly string $type,
        public readonly string $title,
        public readonly ?string $detail = null,
    ) {
        parent::__construct($detail ?? $title);
    }

    public function toResponse(): JsonResponse
    {
        return self::response($this->status, $this->type, $this->title, $this->detail);
    }

    public static function response(int $status, string $type, string $title, ?string $detail = null): JsonResponse
    {
        $problem = ['type' => self::TYPE_PREFIX.$type, 'title' => $title, 'status' => $status];
        if (null !== $detail) {
            $problem['detail'] = $detail;
        }

        return new JsonResponse($problem, $status, ['Content-Type' => 'application/problem+json']);
    }

    public static function clientNotFound(): self
    {
        return new self(404, 'client-not-found', 'Unknown client', 'Register the client again.');
    }

    public static function invalidBody(string $detail): self
    {
        return new self(422, 'invalid-body', 'Invalid request body', $detail);
    }
}
