<?php

namespace App\Tests\Shared;

use App\Accounts\AccountRepository;
use App\Events\EventSetup;
use App\Shared\LoadTestData;
use App\Shared\LoadTestPrepareCommand;
use App\Shared\LoadTestSignIn;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\Fixtures;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Purpose: Tests the load test preparation, above all that it won't empty another database.
 */
final class LoadTestPrepareTest extends DatabaseTestCase
{
    public function testRefusesToRunOutsideTheLoadTestEnvironment(): void
    {
        (new Fixtures($this->db))->account();
        $output = new BufferedOutput();

        // The command from the container knows it is in the "test" environment.
        $command = static::getContainer()->get(LoadTestPrepareCommand::class);

        self::assertSame(1, $command($output, runners: 1, spots: 1));
        self::assertStringContainsString('APP_ENV=loadtest', $output->fetch());
        self::assertSame(1, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM accounts;
            SQL));
    }

    public function testRefusesToEmptyADatabaseThatIsNotForLoadTests(): void
    {
        (new Fixtures($this->db))->account();
        $output = new BufferedOutput();
        $command = new LoadTestPrepareCommand(
            'loadtest',
            $this->db, // app_test, so not a load test database
            $this->data(),
            new LoadTestSignIn(new MockHttpClient()),
        );

        self::assertSame(1, $command($output, runners: 1, spots: 1));
        self::assertStringContainsString('_loadtest', $output->fetch());
        self::assertSame(1, $this->db->fetchOne(<<<'SQL'
            SELECT
                count(*)
            FROM accounts;
            SQL));
    }

    public function testCreatesOnePublishedEventAndRunnersWhoCanSignIn(): void
    {
        $created = $this->data()->create(runners: 3, spots: 2);

        self::assertSame(['runner-1@loadtest.example', 'runner-2@loadtest.example', 'runner-3@loadtest.example'], $created['emails']);
        $this->client->jsonRequest('GET', '/events/'.$created['eventId']);
        $event = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame($created['distanceId'], $event['distances'][0]['id']);
        self::assertSame(2, $event['distances'][0]['spotsLeft']);

        $this->client->jsonRequest('POST', '/sessions', ['email' => $created['emails'][2], 'password' => LoadTestData::PASSWORD]);
        self::assertResponseStatusCodeSame(204);
        $this->client->jsonRequest('POST', '/holds', ['distanceId' => $created['distanceId']]);
        self::assertResponseStatusCodeSame(201);
    }

    public function testSignsInAtMostTwentyAtATimeAndKeepsEachCookie(): void
    {
        $started = $finished = $peak = 0;
        $http = new MockHttpClient(function () use (&$started, &$finished, &$peak): MockResponse {
            $number = ++$started;
            $peak = max($peak, $started - $finished);
            // A generator body runs only when the response is read, which marks it finished.
            $body = (function () use (&$finished): \Generator {
                ++$finished;
                yield ' '; // an empty chunk would mean "timed out"
            })();

            return new MockResponse($body, [
                'http_code' => 204,
                'response_headers' => ["set-cookie: PHPSESSID=s$number; path=/; httponly"],
            ]);
        });
        $emails = array_map(fn (int $i) => "runner-$i@loadtest.example", range(1, 45));

        $cookies = (new LoadTestSignIn($http))->signIn('http://nginx', $emails, 'a password');

        self::assertSame(20, $peak);
        self::assertCount(45, $cookies);
        self::assertSame('PHPSESSID=s1', $cookies[0]);
        self::assertSame('PHPSESSID=s45', $cookies[44]);
    }

    public function testARefusedSignInFailsLoudly(): void
    {
        $http = new MockHttpClient(new MockResponse('{"error":"too_many_attempts"}', ['http_code' => 429]));

        $this->expectExceptionMessage('Sign-in 1 of 1 failed: status 429');

        (new LoadTestSignIn($http))->signIn('http://nginx', ['runner-1@loadtest.example'], 'a password');
    }

    public function testASignInWithoutACookieFailsLoudly(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['http_code' => 204]));

        $this->expectExceptionMessage('Sign-in 1 of 1 failed: status 204, no session cookie');

        (new LoadTestSignIn($http))->signIn('http://nginx', ['runner-1@loadtest.example'], 'a password');
    }

    public function testACookieFileThatCannotBeWrittenFailsLoudly(): void
    {
        $this->expectExceptionMessage('Could not write /no/such/folder/sessions.json');

        LoadTestPrepareCommand::writeSessionsFile('/no/such/folder/sessions.json', ['cookies' => []]);
    }

    private function data(): LoadTestData
    {
        return new LoadTestData(
            $this->db,
            static::getContainer()->get(AccountRepository::class),
            static::getContainer()->get(PasswordHasherFactoryInterface::class),
            new EventSetup($this->db),
        );
    }
}
