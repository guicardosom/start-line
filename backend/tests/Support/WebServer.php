<?php

namespace App\Tests\Support;

use Symfony\Component\Process\Process;

/**
 * The app behind PHP's built-in web server, for tests that need what the KernelBrowser
 * replaces: the real session handler, and requests that run at the same time.
 *
 * It runs in the "dev" environment, which has the real session handler and payment provider.
 */
final class WebServer
{
    /** The application_name of the server's database connections, as in pg_stat_activity. */
    public const APPLICATION_NAME = 'web-server-test';

    private function __construct(
        private readonly Process $process,
        public readonly string $url,
    ) {
    }

    /**
     * Starts the server and returns once it accepts connections.
     *
     * Call stop() when done, also after a failure.
     *
     * @param string $databaseUrl The database the server uses. "dev" adds no "_test" suffix,
     *                            so this must name the test database itself.
     *
     * @throws \RuntimeException If the server doesn't answer within 10 seconds.
     */
    public static function start(string $databaseUrl): self
    {
        $address = '127.0.0.1:'.self::freePort();
        $process = new Process(
            // The "-d" settings keep arguments, such as names and tokens, out of stack traces, and
            // PHP's errors out of the answers. "log_errors", off in this container, sends them to
            // stderr instead of losing them.
            ['php', '-d', 'zend.exception_ignore_args=1', '-d', 'display_errors=0', '-d', 'log_errors=1', '-S', $address, '-t', 'public', 'public/index.php'],
            \dirname(__DIR__, 2),
            [
                'APP_ENV' => 'dev',
                'DATABASE_URL' => $databaseUrl,
                'DATABASE_PERSISTENT' => '0',
                // libpq reads it, so it names the session's connection as well as Doctrine's.
                'PGAPPNAME' => self::APPLICATION_NAME,
                // One request can wait for the provider while another is answered.
                'PHP_CLI_SERVER_WORKERS' => '2',
                // "false" removes a variable. Inherited from PHPUnit, this one would let the
                // .env files override the variables above.
                'SYMFONY_DOTENV_VARS' => false,
            ],
            timeout: null,
        );
        $server = new self($process, 'http://'.$address);
        $process->start();

        $deadline = microtime(true) + 10;
        do {
            // @: refused connections are expected until the server listens.
            $connection = @stream_socket_client('tcp://'.$address);
            if (false !== $connection) {
                fclose($connection);

                return $server;
            }
            usleep(20_000);
        } while ($process->isRunning() && microtime(true) < $deadline);

        $server->stop();

        throw new \RuntimeException('The web server did not start. '.$process->getErrorOutput());
    }

    /**
     * What the server has written to stderr so far: its request log, the app's log and PHP's
     * errors. It can quote what a request sent, so redact it before showing it.
     */
    public function errorOutput(): string
    {
        return $this->process->getErrorOutput();
    }

    /**
     * Stops the server and its worker processes.
     */
    public function stop(): void
    {
        $this->process->stop();
    }

    private static function freePort(): int
    {
        // Port 0 lets the system pick one that is free.
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }
}
