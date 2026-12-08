<?php

declare(strict_types=1);

namespace RemoteMessenger\Message;

final class RemoteMessageRegistry implements RemoteMessageRegistryInterface
{
    /** @var array<class-string, string> */
    private readonly array $typesByClass;

    /**
     * @param array<string, array{class-string, bool}> $types wire name => [class, inbound]
     */
    public function __construct(private readonly array $types = [])
    {
        $byClass = [];
        foreach ($types as $type => [$class]) {
            $byClass[$class] = $type;
        }
        $this->typesByClass = $byClass;
    }

    public function getType(string $class): ?string
    {
        return $this->typesByClass[$class] ?? null;
    }

    public function getClass(string $type): ?string
    {
        return $this->types[$type][0] ?? null;
    }

    public function isInbound(string $type): bool
    {
        return $this->types[$type][1] ?? false;
    }

    public function all(): array
    {
        return array_map(static fn (array $entry): string => $entry[0], $this->types);
    }
}
