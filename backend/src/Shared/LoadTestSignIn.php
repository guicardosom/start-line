<?php

namespace App\Shared;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Purpose: Signs the runners in over HTTP, so the rush itself does no password hashing.
 */
final class LoadTestSignIn
{
    // NFR-16 counts a sign-in while it is in progress and refuses more than 25 at
    // once from one address, so this stays below that.
    private const AT_A_TIME = 20;

    /**
     * Purpose: Receive the HTTP client.
     */
    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    /**
     * Purpose: Sign every runner in, a batch at a time.
     * Changes: The app creates one session per runner.
     * Implements: NFR-16
     *
     * @param string       $baseUrl  Where the app listens.
     * @param list<string> $emails   The runners' emails.
     * @param string       $password The password they all share.
     *
     * @return list<string> One "PHPSESSID=..." per email, in the same order.
     *
     * @throws \RuntimeException If any sign-in isn't a 204 with a session cookie.
     */
    public function signIn(string $baseUrl, array $emails, #[\SensitiveParameter] string $password): array
    {
        $cookies = [];
        foreach (array_chunk($emails, self::AT_A_TIME) as $batch) {
            // Unlike HttpClient in .NET there are no tasks to await: request() starts
            // the request and returns at once, and reading the response waits for it.
            $responses = [];
            foreach ($batch as $email) {
                $responses[] = $this->http->request('POST', $baseUrl.'/sessions', [
                    'json' => ['email' => $email, 'password' => $password],
                ]);
            }

            foreach ($responses as $response) {
                // getStatusCode() doesn't throw on 4xx or 5xx; "false" stops the other two from doing so.
                $status = $response->getStatusCode();
                $cookie = null;
                foreach ($response->getHeaders(false)['set-cookie'] ?? [] as $header) {
                    if (str_starts_with($header, 'PHPSESSID=')) {
                        $cookie = explode(';', $header, 2)[0];
                    }
                }
                $response->getContent(false);

                if (204 !== $status || null === $cookie) {
                    // Don't leave the rest running. No email in the message: it may be logged.
                    foreach ($responses as $other) {
                        $other->cancel();
                    }

                    throw new \RuntimeException(sprintf('Sign-in %d of %d failed: status %d%s', \count($cookies) + 1, \count($emails), $status, null === $cookie ? ', no session cookie' : ''));
                }
                $cookies[] = $cookie;
            }
        }

        return $cookies;
    }
}
