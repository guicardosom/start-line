<?php

namespace App\Accounts;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;

/**
 * Answers a failed sign-in.
 *
 * Security: A wrong password and an unknown email get the same answer.
 */
final class SignInFailureHandler implements AuthenticationFailureHandlerInterface
{
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): JsonResponse
    {
        // login_throttling reports "blocked" as just another sign-in failure.
        if ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            return new JsonResponse(['error' => 'too_many_attempts'], 429);
        }

        return new JsonResponse(['error' => 'invalid_credentials'], 401);
    }
}
