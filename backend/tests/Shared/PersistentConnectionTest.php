<?php

namespace App\Tests\Shared;

use App\Tests\Support\DatabaseTestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Only PHP-FPM keeps its connection, so this goes over HTTP to the running stack and then
 * looks for the connection the request left behind (D-18).
 */
final class PersistentConnectionTest extends DatabaseTestCase
{
    public function testAWebRequestsConnectionStaysOpenAfterwards(): void
    {
        $before = $this->db->fetchOne('SELECT clock_timestamp()');

        $response = HttpClient::create()->request('GET', 'http://nginx/health');
        self::assertSame(200, $response->getStatusCode());

        // PHP sends the response before the request has finished, so an ordinary connection
        // can still be open here. Half a second lets it close; a persistent one stays.
        usleep(500_000);

        // The web app uses the database "app", not this test's. "SELECT 1" is the health check's query.
        $idle = $this->db->fetchOne(
            <<<'SQL'
                SELECT
                    count(*)
                FROM pg_stat_activity
                WHERE datname = 'app'
                    AND state = 'idle'
                    AND query = 'SELECT 1'
                    AND query_start >= :before;
                SQL,
            ['before' => $before],
        );

        self::assertSame(1, $idle);
    }
}
