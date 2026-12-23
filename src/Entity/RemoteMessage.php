<?php

declare(strict_types=1);

namespace RemoteMessenger\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use RemoteMessenger\Message\MessageState;

/**
 * A message to a remote client and what became of it. Read-only: the bundle writes the table with atomic
 * SQL statements, so that queueing a message never flushes the application's entity manager.
 *
 * Get it from MessageTrackerInterface, which also brings the state up to date (expiry, attempts).
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'remote_messages')]
#[ORM\Index(name: 'remote_messages_due', columns: ['client_id', 'state', 'available_at'])]
#[ORM\Index(name: 'remote_messages_finished', columns: ['client_id', 'finished_at'])]
class RemoteMessage
{
    #[ORM\Id]
    #[ORM\Column(name: 'id', type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: RemoteClientInterface::class)]
    #[ORM\JoinColumn(name: 'client_id', nullable: false, onDelete: 'CASCADE')]
    private RemoteClientInterface $client;

    #[ORM\Column(name: 'type', type: Types::STRING, length: 100)]
    private string $type;

    /** The JSON the client receives, kept as text so that it arrives exactly as it was queued */
    #[ORM\Column(name: 'body', type: Types::TEXT)]
    private string $body;

    #[ORM\Column(name: 'reply_to', type: Types::STRING, length: 100, nullable: true)]
    private ?string $replyTo;

    #[ORM\Column(name: 'state', type: Types::STRING, length: 20, enumType: MessageState::class)]
    private MessageState $state;

    #[ORM\Column(name: 'attempts', type: Types::INTEGER)]
    private int $attempts;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** When it may be delivered (again): for a delivered message, the end of its reservation */
    #[ORM\Column(name: 'available_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $availableAt;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiresAt;

    #[ORM\Column(name: 'finished_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $finishedAt;

    #[ORM\Column(name: 'result', type: Types::TEXT, nullable: true)]
    private ?string $result;

    #[ORM\Column(name: 'reason', type: Types::TEXT, nullable: true)]
    private ?string $reason;

    /**
     * @internal rows are only written by the bundle's MessageStore
     */
    private function __construct()
    {
    }

    /**
     * The id the client sees; the same as in the TransportMessageIdStamp of the envelope dispatch() returned.
     */
    public function getId(): string
    {
        return $this->id;
    }

    public function getClient(): RemoteClientInterface
    {
        return $this->client;
    }

    /**
     * The wire name of the message (#[AsRemoteMessage]).
     */
    public function getType(): string
    {
        return $this->type;
    }

    /**
     * @return array<mixed> the body as the client receives it
     */
    public function getBody(): array
    {
        return self::decode($this->body);
    }

    /**
     * @internal the body as it was queued
     */
    public function getBodyJson(): string
    {
        return $this->body;
    }

    /**
     * The id of the client's message this one answers (see ReplyToStamp).
     */
    public function getReplyTo(): ?string
    {
        return $this->replyTo;
    }

    public function getState(): MessageState
    {
        return $this->state;
    }

    /**
     * How often the message was delivered to the client.
     */
    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return self::utc($this->createdAt);
    }

    public function getAvailableAt(): \DateTimeImmutable
    {
        return self::utc($this->availableAt);
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return null !== $this->expiresAt ? self::utc($this->expiresAt) : null;
    }

    /**
     * When the message was acknowledged, rejected for good, failed or expired.
     */
    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return null !== $this->finishedAt ? self::utc($this->finishedAt) : null;
    }

    /**
     * @return array<mixed>|null what the client sent when it acknowledged the message
     */
    public function getResult(): ?array
    {
        return null !== $this->result ? self::decode($this->result) : null;
    }

    /**
     * The client's reason for its last reject.
     */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    /**
     * The columns hold UTC; Doctrine reads them in PHP's default time zone.
     */
    private static function utc(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }

    /**
     * @return array<mixed>
     */
    private static function decode(string $json): array
    {
        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($data));

        return $data;
    }
}
