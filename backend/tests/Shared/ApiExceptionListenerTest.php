<?php

namespace App\Tests\Shared;

use App\Shared\ApiExceptionListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Purpose: Tests the exception listener on its own.
 */
final class ApiExceptionListenerTest extends TestCase
{
    #[DataProvider('securityExceptions')]
    public function testLeavesSecurityExceptionsAlone(\Throwable $exception): void
    {
        self::assertNull($this->handle($exception)->getResponse());
    }

    /**
     * Purpose: Exceptions that Symfony's security must handle.
     *
     * @return iterable<array{\Throwable}>
     */
    public static function securityExceptions(): iterable
    {
        yield [new AccessDeniedException()];
        yield [new AuthenticationException()];
    }

    #[DataProvider('statuses')]
    public function testTurnsStatusesIntoCodes(int $status, int $expectedStatus, string $code): void
    {
        $response = $this->handle(new HttpException($status))->getResponse();

        self::assertSame($expectedStatus, $response?->getStatusCode());
        self::assertSame('{"error":"'.$code.'"}', $response->getContent());
    }

    /**
     * Purpose: Statuses with the status and error code each must produce.
     *
     * @return iterable<array{int, int, string}>
     */
    public static function statuses(): iterable
    {
        yield [401, 401, 'not_signed_in'];
        yield [403, 403, 'forbidden'];
        yield [415, 422, 'invalid_request'];
    }

    private function handle(\Throwable $exception): ExceptionEvent
    {
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );
        (new ApiExceptionListener())($event);

        return $event;
    }
}
