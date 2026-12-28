<?php

namespace App\Shared;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Turns errors into {"error": "<code>"}.
 *
 * The priority matters: Symfony's firewall handles security exceptions at 1 and its
 * error listener logs at 0, both before this; the HTML error page at -128 never runs
 * once a response is set here.
 */
#[AsEventListener(priority: -64)]
final class ApiExceptionListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();

        // Symfony's security decides between 401 and 403.
        if ($exception instanceof AuthenticationException || $exception instanceof AccessDeniedException) {
            return;
        }

        $status = 500;
        $headers = [];
        if ($exception instanceof HttpExceptionInterface) {
            $status = $exception->getStatusCode();
            $headers = $exception->getHeaders();
        }

        $code = match (true) {
            404 === $status => 'not_found',
            405 === $status => 'method_not_allowed',
            400 === $status, 422 === $status => 'invalid_request',
            $status >= 500 => 'internal_error',
            default => null,
        };

        // Other statuses, such as 401 and 403, keep Symfony's handling.
        if (null === $code) {
            return;
        }

        $event->setResponse(new JsonResponse(
            ['error' => $code],
            400 === $status ? 422 : $status,
            // For example, the Allow header of a 405.
            $headers,
        ));
    }
}
