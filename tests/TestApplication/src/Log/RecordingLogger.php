<?php

declare(strict_types=1);

namespace RemoteMessenger\Tests\TestApplication\Log;

use Psr\Log\AbstractLogger;

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{string, string}> level and message */
    public array $records = [];

    /**
     * @param \Stringable|string $message untyped: psr/log 1 (lowest dependencies) has no types
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        \assert(\is_string($level));
        $this->records[] = [$level, (string) $message];
    }
}
