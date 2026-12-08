<?php

declare(strict_types=1);

namespace RemoteMessenger\Message;

/**
 * Maps the wire names of #[AsRemoteMessage] classes to their PHP classes.
 */
interface RemoteMessageRegistryInterface
{
    /**
     * The wire name of a message class, or null if the class isn't a remote message.
     */
    public function getType(string $class): ?string;

    /**
     * The class registered under a wire name, or null if there is none.
     *
     * @return class-string|null
     */
    public function getClass(string $type): ?string;

    /**
     * Whether clients may send messages of this wire name to the application.
     */
    public function isInbound(string $type): bool;

    /**
     * @return array<string, class-string> wire name => class
     */
    public function all(): array;
}
