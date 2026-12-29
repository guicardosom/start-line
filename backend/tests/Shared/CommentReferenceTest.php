<?php

namespace App\Tests\Shared;

use App\Tests\Support\DatabaseTestCase;

/**
 * Fails when a comment cites a test, requirement, decision, constraint or index that
 * doesn't exist. It can't tell whether the rest of the sentence is true.
 *
 * It reads docs/, which compose.yaml mounts next to the app.
 */
final class CommentReferenceTest extends DatabaseTestCase
{
    public function testReportsEachKindOfBrokenReference(): void
    {
        $comment = <<<'TEXT'
            Holds a spot (SYS-2, SYS-99, D-6, D-6V).
            The index uq_holds_account_id exists, ck_holds_made_up does not.
            @see \App\Tests\Registration\HoldConcurrencyTest::testParallelRunnersNeverOversell()
            @see \App\Tests\Registration\HoldConcurrencyTest::testRenamedAway()
            @see \App\Tests\NoSuchTest
            TEXT;

        self::assertSame([
            'SYS-99',
            'D-6V',
            'ck_holds_made_up',
            '\App\Tests\Registration\HoldConcurrencyTest::testRenamedAway',
            '\App\Tests\NoSuchTest',
        ], $this->brokenReferences($comment));
    }

    public function testEveryReferenceInTheCodeExists(): void
    {
        $broken = [];
        $files = 0;
        foreach (['src', 'tests', 'migrations', 'config'] as $folder) {
            $directory = new \RecursiveDirectoryIterator(\dirname(__DIR__, 2).'/'.$folder, \FilesystemIterator::SKIP_DOTS);
            foreach (new \RecursiveIteratorIterator($directory) as $file) {
                if (!\in_array($file->getExtension(), ['php', 'yaml'], true)) {
                    continue;
                }
                ++$files;
                foreach ($this->brokenReferences($this->comments($file)) as $reference) {
                    $broken[] = $file->getFilename().' cites '.$reference;
                }
            }
        }

        // Proof that it looked at something.
        self::assertGreaterThan(50, $files);
        self::assertSame([], $broken);
    }

    private function comments(\SplFileInfo $file): string
    {
        $source = file_get_contents($file->getPathname());

        if ('yaml' === $file->getExtension()) {
            preg_match_all('/(?:^|\s)#.*$/m', $source, $matches);

            return implode("\n", $matches[0]);
        }

        $comments = array_filter(\PhpToken::tokenize($source), fn (\PhpToken $token) => $token->is([\T_COMMENT, \T_DOC_COMMENT]));

        return implode("\n", array_map(fn (\PhpToken $token) => $token->text, $comments));
    }

    /**
     * @return list<string> Grouped by kind: IDs, then constraints and indexes, then @see.
     */
    private function brokenReferences(string $comments): array
    {
        $docs = \dirname(__DIR__, 3).'/docs/';
        // An ID exists if a table row or a heading in docs/ defines it.
        preg_match_all('/^(?:\| *|### )((?:SYS|RUN|ORG|NFR|AT|D)-\d+)\b/m', file_get_contents($docs.'requirements.md').file_get_contents($docs.'decisions.md'), $defined);
        // Trailing letters are kept, so that a mistyped ID fails instead of matching a shorter one.
        preg_match_all('/\b(?:SYS|RUN|ORG|NFR|AT|D)-\d+[A-Za-z]*/', $comments, $ids);
        $broken = array_diff($ids[0], $defined[1]);

        preg_match_all('/\b(?:pk|fk|uq|ck|idx)_[a-z0-9_]*[a-z0-9]/', $comments, $names);
        $broken = [...$broken, ...array_diff($names[0], $this->databaseNames())];

        preg_match_all('/@see\s+(\\\\[\w\\\\]+)(?:::(\w+)\(\))?/', $comments, $targets, \PREG_SET_ORDER);
        foreach ($targets as $target) {
            $exists = isset($target[2]) ? method_exists($target[1], $target[2]) : class_exists($target[1]);
            if (!$exists) {
                $broken[] = $target[1].(isset($target[2]) ? '::'.$target[2] : '');
            }
        }

        return array_values(array_unique($broken));
    }

    /**
     * @return list<string> Every constraint and index in the database.
     */
    private function databaseNames(): array
    {
        return $this->db->fetchFirstColumn(<<<'SQL'
            SELECT
                conname
            FROM pg_constraint
            UNION
            SELECT
                relname
            FROM pg_class
            WHERE relkind = 'i';
            SQL);
    }
}
