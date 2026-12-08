<?php

declare(strict_types=1);

namespace RemoteMessenger\EventListener;

use RemoteMessenger\Exception\ProblemException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Checks the protocol version of requests to the endpoints, and answers their errors as problem details.
 *
 * @internal
 */
final class ProtocolSubscriber implements EventSubscriberInterface
{
    public const HEADER = 'Remote-Messenger-Protocol';
    public const SUPPORTED_VERSIONS = ['1'];
    public const ROUTE_ATTRIBUTE = '_remote_messenger';

    public static function getSubscribedEvents(): array
    {
        return [
            // after routing (32), before the firewall (8); answers with a response, so nothing is logged as an error
            KernelEvents::REQUEST => ['onRequest', 16],
            KernelEvents::RESPONSE => 'onResponse',
            // after the security listener turned access errors into HTTP errors (1) and after logging (0)
            KernelEvents::EXCEPTION => ['onException', -64],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!self::isProtocolRequest($request)) {
            return;
        }

        // Required on every request: it also blocks cross-site requests, as browsers can't send it without a preflight
        $version = $request->headers->get(self::HEADER);
        if (!\in_array($version, self::SUPPORTED_VERSIONS, true)) {
            $event->setResponse(ProblemException::response(400, 'unsupported-protocol', 'Unsupported protocol version', \sprintf('Send the header "%s" with one of the versions: %s.', self::HEADER, implode(', ', self::SUPPORTED_VERSIONS))));
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (self::isProtocolRequest($event->getRequest())) {
            $event->getResponse()->headers->set(self::HEADER, implode(', ', self::SUPPORTED_VERSIONS));
        }
    }

    public function onException(ExceptionEvent $event): void
    {
        if (!self::isProtocolRequest($event->getRequest())) {
            return;
        }

        // Expected client errors never get here: the endpoints answer them. These are the unexpected ones.
        $exception = $event->getThrowable();
        if ($exception instanceof HttpExceptionInterface) {
            $status = $exception->getStatusCode();
            $type = match ($status) {
                401 => 'unauthenticated',
                403 => 'forbidden',
                404 => 'not-found',
                405 => 'method-not-allowed',
                413 => 'body-too-large',
                429 => 'too-many-requests',
                default => $status >= 500 ? 'server-error' : 'bad-request',
            };
            $title = Response::$statusTexts[$status] ?? 'Error';
            $headers = $exception->getHeaders();
        } else {
            [$status, $type, $title, $headers] = [500, 'server-error', 'Internal Server Error', []];
        }

        $response = ProblemException::response($status, $type, $title);
        $response->headers->add($headers);
        $event->setResponse($response);
        $event->allowCustomResponseCode();
    }

    private static function isProtocolRequest(Request $request): bool
    {
        return true === $request->attributes->get(self::ROUTE_ATTRIBUTE);
    }
}
