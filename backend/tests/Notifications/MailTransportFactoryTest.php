<?php

namespace App\Tests\Notifications;

use App\Notifications\MailTransportFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

final class MailTransportFactoryTest extends TestCase
{
    public function testSmtpTimesOutAfterTenSeconds(): void
    {
        $transport = MailTransportFactory::create('smtp://mail:1025');

        self::assertInstanceOf(SmtpTransport::class, $transport);
        $stream = $transport->getStream();
        self::assertInstanceOf(SocketStream::class, $stream);
        self::assertSame(10.0, $stream->getTimeout());
    }

    public function testNullTransportForTests(): void
    {
        self::assertInstanceOf(NullTransport::class, MailTransportFactory::create('null://null'));
    }
}
