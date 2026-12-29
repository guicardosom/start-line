<?php

namespace App\Shared;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Purpose: The content type check shared by the endpoints that read a JSON body.
 */
final class JsonRequest
{
    /**
     * Purpose: Refuse a request that isn't sent as JSON.
     * Security: Stops plain HTML forms on other sites from posting to these endpoints.
     *
     * @param Request $request Its Content-Type is checked, not its body.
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
