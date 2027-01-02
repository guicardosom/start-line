<?php

/**
 * The payment stand-in: a small payment provider of our own (D-23). Plain PHP, no framework.
 *
 * PHP's built-in server runs this file once for every request, and nothing stays in memory
 * between two requests, so everything is kept in SQLite. The database file is inside the
 * container: it survives "docker compose stop" and is lost when the container is recreated.
 *
 * The token of a charge picks the behaviour:
 *
 *   tok_ok        charges
 *   tok_slow      charges, answers after 2 seconds
 *   tok_timeout   charges, answers after 8 seconds, longer than the app waits
 *   tok_lost      charges, then answers 500
 *   tok_late      waits 3 seconds, then charges if the key is still open
 *   anything else declines (tok_declined is the one to use)
 *
 * Security: Request keys and tokens never go into a URL or an error message, because those
 * reach logs. They travel in request bodies only.
 */
const DATABASE_FILE = '/tmp/payments.sqlite';

/**
 * Runs $work while holding SQLite's only write lock, and commits when it returns.
 *
 * Concurrency: BEGIN IMMEDIATE takes the lock at the start, so what $work reads can't change
 * before it writes. Other requests wait for up to 5 seconds. Never sleep inside.
 */
function transaction(Closure $work): mixed
{
    // ATTR_TIMEOUT is SQLite's busy timeout, in seconds.
    $db = new PDO('sqlite:'.DATABASE_FILE, options: [PDO::ATTR_TIMEOUT => 5]);
    $db->exec('BEGIN IMMEDIATE');
    // If $work throws, the script ends, which closes the connection and rolls back.
    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS charges (
            request_key TEXT NOT NULL,
            result TEXT NOT NULL,
            amount_cents INTEGER NOT NULL,
            CONSTRAINT pk_charges PRIMARY KEY (request_key)
        );
        CREATE TABLE IF NOT EXISTS refunds (
            request_key TEXT NOT NULL,
            charge_key TEXT NOT NULL,
            amount_cents INTEGER NOT NULL,
            CONSTRAINT pk_refunds PRIMARY KEY (request_key),
            CONSTRAINT uq_refunds_charge_key UNIQUE (charge_key)
        );
        SQL);
    $result = $work($db);
    $db->exec('COMMIT');

    return $result;
}

/**
 * @return string|false The key's result ("charged", "declined" or "closed"), false if the key is new.
 */
function resultOf(PDO $db, string $key): string|false
{
    $query = $db->prepare('SELECT result FROM charges WHERE request_key = :key;');
    $query->execute(['key' => $key]);

    return $query->fetchColumn();
}

/**
 * Saves the key's result. The key must be new.
 */
function record(PDO $db, string $key, string $result, int $amountCents): void
{
    $db->prepare(<<<'SQL'
        INSERT INTO charges (request_key, result, amount_cents)
        VALUES (:key, :result, :amount);
        SQL)->execute(['key' => $key, 'result' => $result, 'amount' => $amountCents]);
}

/**
 * Sends the JSON answer and ends the request.
 *
 * @param array<string, mixed> $body
 */
function answer(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body);
    exit;
}

/**
 * The request body. Answers 400 and ends the request if a field is missing or has another type.
 *
 * @param array<string, string> $fields Name => type, as get_debug_type() names it.
 *
 * @return array<string, mixed>
 */
function input(array $fields): array
{
    // php://input is the raw request body; PHP only parses form posts by itself.
    $body = json_decode(file_get_contents('php://input'), true);
    foreach ($fields as $name => $type) {
        if (get_debug_type($body[$name] ?? null) !== $type) {
            answer(400, ['error' => 'bad_request']);
        }
    }

    return $body;
}

function charge(): never
{
    ['key' => $key, 'amountCents' => $amount, 'token' => $token] = input(['key' => 'string', 'amountCents' => 'int', 'token' => 'string']);

    // Before the transaction, not inside it: "close" must be able to get in while we wait.
    if ('tok_late' === $token) {
        sleep(3);
    }

    [$result, $isNew] = transaction(function (PDO $db) use ($key, $amount, $token): array {
        $first = resultOf($db, $key);
        if (false !== $first) {
            return [$first, false];
        }

        $result = in_array($token, ['tok_ok', 'tok_slow', 'tok_timeout', 'tok_lost', 'tok_late'], true) ? 'charged' : 'declined';
        record($db, $key, $result, $amount);

        return [$result, true];
    });

    if ('closed' === $result) {
        answer(409, ['status' => 'closed']);
    }

    // The charge is committed by now. A repeated key gets its first answer at once.
    if ($isNew) {
        match ($token) {
            'tok_slow' => sleep(2),
            'tok_timeout' => sleep(8),
            'tok_lost' => answer(500, ['error' => 'lost']),
            default => null,
        };
    }

    answer(200, ['status' => $result]);
}

/**
 * Says what happened to a key, and refuses a key that has no result from now on (D-19).
 */
function close(): never
{
    ['key' => $key] = input(['key' => 'string']);

    $result = transaction(function (PDO $db) use ($key): string {
        $first = resultOf($db, $key);
        if (false !== $first) {
            return $first;
        }
        record($db, $key, 'closed', 0);

        return 'closed';
    });

    answer(200, ['status' => $result]);
}

function refund(): never
{
    ['key' => $key, 'chargeKey' => $chargeKey, 'amountCents' => $amount] = input(['key' => 'string', 'chargeKey' => 'string', 'amountCents' => 'int']);

    [$status, $body] = transaction(function (PDO $db) use ($key, $chargeKey, $amount): array {
        $repeat = $db->prepare('SELECT 1 FROM refunds WHERE request_key = :key;');
        $repeat->execute(['key' => $key]);
        if (false !== $repeat->fetchColumn()) {
            return [200, ['status' => 'refunded']];
        }

        if ('charged' !== resultOf($db, $chargeKey)) {
            return [404, ['error' => 'no_such_charge']];
        }

        $other = $db->prepare('SELECT 1 FROM refunds WHERE charge_key = :charge_key;');
        $other->execute(['charge_key' => $chargeKey]);
        if (false !== $other->fetchColumn()) {
            return [409, ['error' => 'already_refunded']];
        }

        $db->prepare(<<<'SQL'
            INSERT INTO refunds (request_key, charge_key, amount_cents)
            VALUES (:key, :charge_key, :amount);
            SQL)->execute(['key' => $key, 'charge_key' => $chargeKey, 'amount' => $amount]);

        return [200, ['status' => 'refunded']];
    });

    answer($status, $body);
}

/**
 * Counts the money that moved: successful charges and refunds. For tests.
 */
function totals(): never
{
    answer(200, transaction(fn (PDO $db): array => $db->query(<<<'SQL'
        SELECT
            (SELECT count(*) FROM charges WHERE result = 'charged') AS charges,
            (SELECT coalesce(sum(amount_cents), 0) FROM charges WHERE result = 'charged') AS chargedCents,
            (SELECT count(*) FROM refunds) AS refunds,
            (SELECT coalesce(sum(amount_cents), 0) FROM refunds) AS refundedCents;
        SQL)->fetch(PDO::FETCH_ASSOC)));
}

match ($_SERVER['REQUEST_METHOD'].' '.$_SERVER['REQUEST_URI']) {
    'POST /charges' => charge(),
    'POST /charges/close' => close(),
    'POST /refunds' => refund(),
    'GET /totals' => totals(),
    default => answer(404, ['error' => 'not_found']),
};
