<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\TestApplication\MessageHandler;

use RemoteMessenger\Stamp\FromClientStamp;
use RemoteMessenger\Stamp\ReplyToStamp;
use RemoteMessenger\Tests\TestApplication\Message\BinLocated;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class BinLocatedHandler
{
    /** @var list<array{BinLocated, FromClientStamp, ?ReplyToStamp}> */
    public array $handled = [];
    public bool $fail = false;

    public function __invoke(BinLocated $message, FromClientStamp $from, ?ReplyToStamp $replyTo = null): void
    {
        if ($this->fail) {
            throw new \RuntimeException('The application is out of order');
        }
        $this->handled[] = [$message, $from, $replyTo];
    }
}
