<?php

namespace App\Shared;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class JsonRequest
{
    /**
     * Refuses a request that isn't sent as JSON.
     *
     * Security: This stops plain HTML forms on other sites from posting to JSON endpoints.
     *
     * @throws UnprocessableEntityHttpException If the content type isn't JSON.
     */
    public static function requireJson(Request $request): void
    {
        // The same test json_login uses.
        if (!str_contains($request->getContentTypeFormat() ?? '', 'json')) {
            throw new UnprocessableEntityHttpException();
        }
    }
}
