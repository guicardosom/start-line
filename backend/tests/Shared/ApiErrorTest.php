<?php

namespace App\Tests\Shared;

use App\Tests\Support\DatabaseTestCase;
use Monolog\Handler\TestHandler;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Purpose: Tests that errors reach the client as JSON codes.
 */
final class ApiErrorTest extends DatabaseTestCase
{
    public function testUnknownRouteReturnsNotFound(): void
    {
        $this->client->request('GET', '/no-such-route');

        $this->assertError(404, 'not_found');
    }

    public function testWrongMethodReturnsMethodNotAllowed(): void
    {
        $this->client->request('DELETE', '/health');

        $this->assertError(405, 'method_not_allowed');
        self::assertResponseHeaderSame('Allow', 'GET');
    }

    public function testBadRequestReturnsInvalidRequest(): void
    {
        $this->throwDuringRequest(new BadRequestHttpException('Malformed JSON'));

        $this->client->request('GET', '/health');

        $this->assertError(422, 'invalid_request');
    }

    public function testUnexpectedExceptionIsHiddenButLogged(): void
    {
        $this->throwDuringRequest(new \RuntimeException('secret detail'));

        $this->client->request('GET', '/health');

        $this->assertError(500, 'internal_error');
        self::assertStringNotContainsString('secret detail', (string) $this->client->getResponse()->headers);

        /** @var TestHandler $logs */
        $logs = static::getContainer()->get('monolog.handler.test');
        self::assertTrue($logs->hasCriticalThatContains('secret detail'));
    }

    public function testSecurityExceptionsAreLeftToSymfonySecurity(): void
    {
        $this->throwDuringRequest(new AccessDeniedException());

        $this->client->request('GET', '/health');

        // Nobody is signed in, so Symfony's firewall answers 401.
        $this->assertError(401, 'not_signed_in');
    }

    private function throwDuringRequest(\Throwable $exception): void
    {
        // Priority 0 runs after routing and the firewall, like a controller would.
        static::getContainer()->get('event_dispatcher')->addListener(
            KernelEvents::REQUEST,
            static function (RequestEvent $event) use ($exception): void {
                // Not for the sub-request that renders an error page, or it would loop.
                if ($event->isMainRequest()) {
                    throw $exception;
                }
            },
        );
    }

    private function assertError(int $status, string $code): void
    {
        self::assertResponseStatusCodeSame($status);
        // The whole body: nothing but the code.
        self::assertSame('{"error":"'.$code.'"}', $this->client->getResponse()->getContent());
    }
}
