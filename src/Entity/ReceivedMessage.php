<?php

declare(strict_types=1);

namespace RemoteMessenger\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Remembers the id of a message a client sent, so that a repeated request isn't handled twice.
 *
 * @internal
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'remote_received_messages')]
class ReceivedMessage
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: RemoteClientInterface::class)]
    #[ORM\JoinColumn(name: 'client_id', nullable: false, onDelete: 'CASCADE')]
    private RemoteClientInterface $client;

    #[ORM\Id]
    #[ORM\Column(name: 'message_id', type: Types::STRING, length: 36)]
    private string $messageId;

    #[ORM\Column(name: 'received_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $receivedAt;

    private function __construct()
    {
    }

    public function getClient(): RemoteClientInterface
    {
        return $this->client;
    }

    public function getMessageId(): string
    {
        return $this->messageId;
    }

    public function getReceivedAt(): \DateTimeImmutable
    {
        return $this->receivedAt;
    }
}
