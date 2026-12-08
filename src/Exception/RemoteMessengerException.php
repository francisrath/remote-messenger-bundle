<?php

declare(strict_types=1);

namespace RemoteMessenger\Exception;

/**
 * A message can't be sent to a remote client (no or unknown client, unapproved, type not handled, …).
 */
class RemoteMessengerException extends \RuntimeException
{
}
