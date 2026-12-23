<?php

declare(strict_types=1);

namespace RemoteMessenger\Message;

use RemoteMessenger\Entity\RemoteClientInterface;
use RemoteMessenger\Entity\RemoteMessage;

/**
 * Tells what became of the messages to remote clients.
 *
 * Both methods first mark the client's expired and failed messages as such (and dispatch their events), so
 * the state is right even if the client has been offline since.
 */
interface MessageTrackerInterface
{
    /**
     * @param string $id the id from the TransportMessageIdStamp of the envelope dispatch() returned
     *
     * @return RemoteMessage|null null if the id is unknown or the message was finished longer than
     *                            keep_finished_seconds ago
     */
    public function find(string $id): ?RemoteMessage;

    /**
     * @return list<RemoteMessage> the client's messages, newest first
     */
    public function findRecent(RemoteClientInterface $client, int $limit = 50): array;
}
