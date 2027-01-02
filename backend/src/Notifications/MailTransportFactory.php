<?php

namespace App\Notifications;

use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Makes the connection to the mail server, in place of Symfony's own mailer service
 * (config/packages/mailer.yaml).
 */
final class MailTransportFactory
{
    // For connecting, and again for each answer. Symfony's MAILER_DSN has no option for it, and
    // PHP's default is 60.
    private const TIMEOUT_SECONDS = 10;

    /**
     * @param string $dsn Such as "smtp://mail:1025", or "null://null" to send nothing.
     */
    public static function create(#[\SensitiveParameter] string $dsn): TransportInterface
    {
        // Without a logger or an event dispatcher, so nothing else sees the emails.
        $transport = Transport::fromDsn($dsn);
        if ($transport instanceof SmtpTransport && ($stream = $transport->getStream()) instanceof SocketStream) {
            $stream->setTimeout(self::TIMEOUT_SECONDS);
            // Never test the connection before an email. If that failed, Symfony would connect
            // again within send(), and a server that turns the connection away would look like one
            // that refuses the email. OutboxSender connects before it takes an email.
            $transport->setPingThreshold(\PHP_INT_MAX);
        }

        return $transport;
    }
}
