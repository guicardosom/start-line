<?php

namespace App\Shared;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Purpose: Turns errors into {"error": "<code>"}.
 *
 * The priority matters: Symfony's firewall handles security exceptions at 1 and its
 * error listener logs at 0, both before this; the HTML error page at -128 never runs
 * once a response is set here.
 */
#[AsEventListener(priority: -64)]
final class ApiExceptionListener
{
    /**
     * Purpose: Set the JSON response for an exception. Security exceptions, and statuses
     * without a code here, are left to Symfony.
     *
     * @param ExceptionEvent $event The exception; receives the response.
     */
    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();

        // Symfony's security decides between 401 and 403, then throws an HTTP
        // exception with that status, which is handled below.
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
            401 === $status => 'not_signed_in',
            403 === $status => 'forbidden',
            404 === $status => 'not_found',
            405 === $status => 'method_not_allowed',
            400 === $status, 415 === $status, 422 === $status => 'invalid_request',
            $status >= 500 => 'internal_error',
            default => null,
        };

        // Other statuses keep Symfony's handling.
        if (null === $code) {
            return;
        }

        $event->setResponse(new JsonResponse(
            ['error' => $code],
            400 === $status || 415 === $status ? 422 : $status,
            // For example, the Allow header of a 405.
            $headers,
        ));
    }
}
