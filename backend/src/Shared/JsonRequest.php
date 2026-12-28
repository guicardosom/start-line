<?php

namespace App\Shared;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class JsonRequest
{
    public static function requireJson(Request $request): void
    {
        // The same test json_login uses. It also stops plain HTML forms on other sites.
        if (!str_contains($request->getContentTypeFormat() ?? '', 'json')) {
            throw new UnprocessableEntityHttpException();
        }
    }
}
