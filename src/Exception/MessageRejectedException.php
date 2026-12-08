<?php

declare(strict_types=1);

namespace RemoteMessenger\Exception;

/**
 * Describes a client's final reject in the ErrorDetailsStamp of a message sent to the failure transport.
 */
final class MessageRejectedException extends \RuntimeException
{
}
