<?php

namespace App\Shared;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Purpose: Empties the load test database, fills it with known data and signs the runners in.
 */
#[AsCommand(name: 'app:loadtest:prepare', description: 'Reset the load test database and sign in the runners')]
final class LoadTestPrepareCommand
{
    /**
     * Purpose: Receive the environment name, connection, test data and sign-in.
     */
    public function __construct(
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        private readonly Connection $db,
        private readonly LoadTestData $data,
        private readonly LoadTestSignIn $signIn,
    ) {
    }

    /**
     * Purpose: Run app:loadtest:prepare.
     * Security: Refuses unless APP_ENV is loadtest and the database name ends in _loadtest.
     * Changes: Empties the database, adds the test data and sessions, and writes the sessions file.
     *
     * @param OutputInterface $output       Receives refusals, then the row count of each table.
     * @param int             $runners      How many runners to create and sign in.
     * @param int             $spots        Capacity of the one distance.
     * @param string          $baseUrl      Where the app listens.
     * @param string          $sessionsFile Where to write the session cookies for k6.
     *
     * @return int Exit code: success, or failure if it refused to run.
     *
     * @throws \RuntimeException If a sign-in fails or the file can't be written.
     */
    public function __invoke(
        OutputInterface $output,
        #[Option(description: 'How many runners to create and sign in')]
        int $runners = 5000,
        #[Option(description: 'Capacity of the one distance')]
        int $spots = 500,
        #[Option(description: 'Where the app listens')]
        string $baseUrl = 'http://nginx',
        #[Option(description: 'Where to write the session cookies')]
        string $sessionsFile = '/loadtest/sessions.json',
    ): int {
        // This deletes everything, so both must hold: the environment and the database.
        if ('loadtest' !== $this->environment) {
            $output->writeln('Refusing to run: this only works with APP_ENV=loadtest.');

            return Command::FAILURE;
        }
        $database = $this->db->fetchOne('SELECT current_database()');
        if (!str_ends_with($database, '_loadtest')) {
            $output->writeln(sprintf('Refusing to empty "%s": the database name must end in _loadtest.', $database));

            return Command::FAILURE;
        }
        if ($runners < 1 || $spots < 1) {
            $output->writeln('--runners and --spots must be at least 1.');

            return Command::FAILURE;
        }

        $this->emptyDatabase();
        $created = $this->data->create($runners, $spots);
        $cookies = $this->signIn->signIn($baseUrl, $created['emails'], LoadTestData::PASSWORD);
        if (\count(array_unique($cookies)) !== $runners) {
            throw new \RuntimeException('Expected a different session cookie for every runner.');
        }

        self::writeSessionsFile($sessionsFile, [
            'eventId' => $created['eventId'],
            'distanceId' => $created['distanceId'],
            'cookies' => $cookies,
        ]);

        $output->writeln(sprintf('Signed in %d runners. Rows in %s:', \count($cookies), $database));
        foreach ($this->tables() as $table) {
            // A table name can't be a bound parameter, so it is quoted into the text.
            $rows = $this->db->fetchOne(sprintf(<<<'SQL'
                SELECT
                    count(*)
                FROM %s;
                SQL, $this->db->quoteSingleIdentifier($table)));
            $output->writeln(sprintf('  %-28s %d', $table, $rows));
        }

        return Command::SUCCESS;
    }

    /**
     * Purpose: Write what k6 reads before the rush.
     *
     * @param string               $file     Path of the JSON file; replaced if it exists.
     * @param array<string, mixed> $sessions Event ID, distance ID and one cookie per runner.
     *
     * @throws \RuntimeException If the file can't be written.
     */
    public static function writeSessionsFile(string $file, array $sessions): void
    {
        // Unlike File.WriteAllText in .NET this doesn't throw: it warns and returns
        // false, and k6 would then use the previous run's cookies.
        if (false === @file_put_contents($file, json_encode($sessions, \JSON_THROW_ON_ERROR))) {
            throw new \RuntimeException('Could not write '.$file);
        }
    }

    /**
     * Purpose: Empty every table but the migration history. Touching other modules' tables is a
     * deliberate exception to NFR-14, for a throwaway database.
     */
    private function emptyDatabase(): void
    {
        $tables = array_diff($this->tables(), ['doctrine_migration_versions']);
        // Table names can't be bound parameters, so they are quoted instead.
        $quoted = array_map($this->db->quoteSingleIdentifier(...), $tables);
        $this->db->executeStatement('TRUNCATE '.implode(', ', $quoted).' RESTART IDENTITY CASCADE');
    }

    /**
     * @return list<string> Every table in the public schema.
     */
    private function tables(): array
    {
        return $this->db->fetchFirstColumn(<<<'SQL'
            SELECT
                tablename
            FROM pg_tables
            WHERE schemaname = 'public'
            ORDER BY tablename;
            SQL);
    }
}
