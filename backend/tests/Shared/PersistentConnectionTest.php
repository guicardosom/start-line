<?php

namespace App\Tests\Shared;

use App\Tests\Support\DatabaseTestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Only PHP-FPM keeps its connection, so this goes over HTTP to the running stack and looks
 * for a request answered on a connection that was opened before it (D-18).
 */
final class PersistentConnectionTest extends DatabaseTestCase
{
    // More than the PHP-FPM workers (fpm-pool.conf), so at least one serves twice.
    private const MAX_REQUESTS = 100;

    public function testAWebRequestReusesAnEarlierConnection(): void
    {
        $http = HttpClient::create();

        for ($i = 0; $i < self::MAX_REQUESTS; ++$i) {
            $start = $this->db->fetchOne('SELECT clock_timestamp()');
            self::assertSame(200, $http->request('GET', 'http://nginx/health')->getStatusCode());

            // The web app uses the database "app", not this test's. "SELECT 1" is the
            // health check's query.
            $reused = $this->db->fetchOne(
                <<<'SQL'
                    SELECT
                        count(*)
                    FROM pg_stat_activity
                    WHERE datname = 'app'
                        AND query = 'SELECT 1'
                        AND backend_start < :start
                        AND query_start >= :start;
                    SQL,
                ['start' => $start],
            );

            if ($reused > 0) {
                return;
            }
        }

        self::fail(sprintf('None of %d requests reused a database connection.', self::MAX_REQUESTS));
    }
}
