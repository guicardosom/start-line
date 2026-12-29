<?php

namespace App\Accounts;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;

/**
 * Purpose: Answers a failed sign-in.
 * Security: One answer for a wrong password and an unknown email.
 */
final class SignInFailureHandler implements AuthenticationFailureHandlerInterface
{
    /**
     * Purpose: Turn a sign-in failure into the API's error response.
     * Implements: NFR-16
     *
     * @param Request                 $request   The sign-in request.
     * @param AuthenticationException $exception Why it failed.
     *
     * @return JsonResponse 429 too_many_attempts if throttled, otherwise 401 invalid_credentials.
     */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): JsonResponse
    {
        // login_throttling reports "blocked" as just another sign-in failure.
        if ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            return new JsonResponse(['error' => 'too_many_attempts'], 429);
        }

        return new JsonResponse(['error' => 'invalid_credentials'], 401);
    }
}
