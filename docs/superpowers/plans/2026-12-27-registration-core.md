# Registration Core Implementation Plan (plan 1 of 4)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Signed-in runners can hold one of a limited number of spots, abandoned holds expire, and a load test shows the race is never oversold.

**Architecture:** A modular monolith: one Symfony codebase running as a web app and a background worker, with one PostgreSQL database. Capacity is guarded by one conditional `UPDATE` on `distance.spots_taken`. This plan has no payments and no user interface.

**Tech Stack:** PHP 8.5, Symfony 7.4 LTS, Doctrine DBAL and Migrations (no ORM), PostgreSQL 18, nginx with PHP-FPM, PHPUnit, k6, Docker Compose.

**Spec:** Local copies are in `docs/requirements.md`, `docs/design.md` and `docs/decisions.md`. The originals:
- Requirements: https://claude.ai/artifact/3sGQsMUeRL7cHSkNRWX6Wn
- Design: https://claude.ai/artifact/HUhXGSVrKe728Q8JJh1sqL
- Decision log: https://claude.ai/artifact/RN5JMuEVESZyZBxknCdysq

**The four plans**

| Plan | Delivers |
|---|---|
| **1. Registration core (this one)** | Accounts, event browsing, holds, expiry, first load test |
| 2. Payment and confirmation | Payment stand-in, crash recovery, registrations, refunds, emails |
| 3. Organizer tools | Create events, view and export participants, cancel |
| 4. React app | Browse, checkout with countdown, organizer screens |

## Global Constraints

- Everything runs locally and costs nothing. One command, `make up`, starts it all (NFR-15).
- Modules are `App\Accounts`, `App\Events` and `App\Registration`. A module queries only its own tables and uses other modules through their public classes (NFR-14).
- `spots_taken` never exceeds `capacity` (NFR-1). Only `SpotCounter` changes it.
- A hold lasts exactly 10 minutes. Payment status never extends it.
- An account has at most one active hold (SYS-2).
- An expired hold's spot returns within 30 seconds (NFR-7). The worker runs every 10 seconds.
- No cache (D-13). No external calls inside a database transaction.
- Prices are integer cents. Times are `timestamptz`, in UTC.
- Error responses are JSON: `{"error": "<code>"}`.
- Passwords are hashed, and emails, names and passwords never appear in logs (NFR-11).
- SQL uses bound parameters only.
- Database tests commit for real and truncate tables between tests. They never wrap a test in a transaction, because the behaviour under test spans connections.

## Review Focus

Each line has a test in the task named.

1. A runner's hold ran out seconds ago, but the worker hasn't expired it yet: they can hold again right away (Task 5).
2. Someone requests a distance that doesn't exist or belongs to a draft event: 404, not a hold and not a 500 (Task 5).
3. Registration opens or closes at the exact second of the request: open at the opening time, closed at the closing time (Task 5).
4. Someone signs up with `Ana@Example.com` when `ana@example.com` exists: 409, not a second account (Task 4).
5. A runner opens another runner's order: 404, revealing nothing (Task 5).

## File Structure

```
Makefile, compose.yaml, compose.loadtest.yaml
docker/php/Dockerfile, docker/php/fpm-pool.conf, docker/nginx/default.conf
backend/
  migrations/                    one migration per task that needs one
  src/Shared/                    Clock setup, request ID, health check
  src/Accounts/                  AccountRepository, AccountUser, AccountUserProvider, controller
  src/Events/                    SpotCounter, EventCatalog, controller
  src/Registration/              HoldService, HoldExpirer, CounterCheck, OrderReader, controllers, worker command
  tests/Support/DatabaseTestCase.php, tests/Support/Fixtures.php
  tests/<Module>/
loadtest/rush.js, loadtest/lock-waits.sh, loadtest/results/
docs/
```

---

### Task 1: Running skeleton

**Files:**
- Create: `Makefile`, `compose.yaml`, `docker/**`, `backend/` (Symfony skeleton), `.gitignore`
- Create: `backend/src/Shared/HealthController.php`, `backend/src/Shared/RequestIdSubscriber.php`, `backend/src/Shared/RequestIdLogProcessor.php`
- Test: `backend/tests/Shared/HealthTest.php`, `backend/tests/Support/DatabaseTestCase.php`

**Interfaces:**
- Produces: `make up`, `make down`, `make test`, `make migrate`. App at `http://localhost:8080`.
- Produces: `DatabaseTestCase` (extends Symfony's `WebTestCase`) with `protected Connection $db` and truncation of every table except `doctrine_migration_versions` in `setUp()`.
- Produces: an autowired `Psr\Clock\ClockInterface`, replaceable by `Symfony\Component\Clock\MockClock` in tests.

- [ ] **Step 1: Create the containers**

Services: `nginx` (port 8080), `app` (PHP-FPM) and `db`. Set `pm = static` and `pm.max_children = 20` in the FPM pool, and `max_connections=100`, `log_lock_waits=on`, `shared_preload_libraries=pg_stat_statements` on Postgres. The `db` service has a health check, and the data volume is named. `make up` builds, waits for health, then runs migrations.

- [ ] **Step 2: Create the Symfony project**

`composer create-project symfony/skeleton:"7.4.*" backend`, then add `doctrine/dbal`, `doctrine/doctrine-bundle`, `doctrine/doctrine-migrations-bundle`, `symfony/clock`, `symfony/security-bundle`, `symfony/validator`, `symfony/monolog-bundle`, and `symfony/test-pack` for development. Use a separate `app_test` database in the test environment.

- [ ] **Step 3: Write the failing tests**

```php
public function testHealthReportsDatabase(): void
{
    $this->client->request('GET', '/health');
    self::assertResponseStatusCodeSame(200);
    self::assertJsonStringEqualsJsonString('{"status":"ok"}', $this->client->getResponse()->getContent());
}

public function testEveryResponseHasARequestId(): void
{
    $this->client->request('GET', '/health');
    self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $this->client->getResponse()->headers->get('X-Request-Id'));
}
```

- [ ] **Step 4: Run `make test`.** Expected: both fail with 404.

- [ ] **Step 5: Implement**

`HealthController` runs `SELECT 1`. `RequestIdSubscriber` creates a UUID per request and sets the `X-Request-Id` response header. `RequestIdLogProcessor` adds it to every log record as `extra.request_id`.

- [ ] **Step 6: Run `make down && make up && make test`.** Expected: PASS, and `curl localhost:8080/health` returns `{"status":"ok"}`.

- [ ] **Step 7: Commit** `feat: running skeleton with health check and request IDs`

---

### Task 2: Schema that enforces the rules

**Files:**
- Create: `backend/migrations/Version<timestamp>.php`, `backend/tests/Support/Fixtures.php`
- Test: `backend/tests/Registration/SchemaRulesTest.php`

**Interfaces:**
- Produces the tables below. Later plans add `participant`, `registration`, `payment`, `refund` and `outbox`.
- Produces `Fixtures(Connection $db)` with:
  - `account(string $email = 'runner@example.com', string $role = 'runner'): int`
  - `event(array $overrides = []): int` (published, opened 1 hour ago, closes in 1 day)
  - `distance(int $eventId, int $capacity = 10, int $priceCents = 5000): int`

- [ ] **Step 1: Write the failing tests**

Each inserts rows directly and expects the database itself to refuse:

- `testSpotsTakenCannotExceedCapacity`: `UPDATE distance SET spots_taken = capacity + 1` throws a `DriverException`
- `testSpotsTakenCannotGoBelowZero`: same, with `-1`
- `testAccountCannotHaveTwoActiveHolds`: the second active hold throws `UniqueConstraintViolationException`
- `testAccountCanHoldAgainAfterExpiry`: one `expired` and one `active` hold are both accepted
- `testEmailIsUniqueIgnoringCase`: `ana@example.com` then `Ana@Example.com` throws `UniqueConstraintViolationException`

- [ ] **Step 2: Run `make test`.** Expected: FAIL, tables don't exist.

- [ ] **Step 3: Write the migration**

```sql
CREATE TABLE account (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  email TEXT NOT NULL,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL CHECK (role IN ('runner', 'organizer')),
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX account_email_unique ON account (lower(email));

CREATE TABLE event (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  organizer_id BIGINT NOT NULL REFERENCES account (id),
  name TEXT NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  location TEXT NOT NULL,
  event_date DATE NOT NULL,
  time_zone TEXT NOT NULL,
  opens_at TIMESTAMPTZ NOT NULL,
  closes_at TIMESTAMPTZ NOT NULL,
  status TEXT NOT NULL CHECK (status IN ('draft', 'published')),
  CHECK (opens_at < closes_at)
);

CREATE TABLE distance (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  event_id BIGINT NOT NULL REFERENCES event (id),
  name TEXT NOT NULL,
  price_cents INTEGER NOT NULL CHECK (price_cents >= 0),
  capacity INTEGER NOT NULL CHECK (capacity >= 0),
  spots_taken INTEGER NOT NULL DEFAULT 0,
  CONSTRAINT spots_within_capacity CHECK (spots_taken BETWEEN 0 AND capacity)
);
CREATE INDEX distance_event ON distance (event_id);

CREATE TABLE orders (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  account_id BIGINT NOT NULL REFERENCES account (id),
  price_cents INTEGER NOT NULL,
  status TEXT NOT NULL CHECK (status IN ('open', 'completed', 'expired', 'refunded')),
  created_at TIMESTAMPTZ NOT NULL
);
CREATE INDEX orders_account ON orders (account_id);

CREATE TABLE hold (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  order_id BIGINT NOT NULL REFERENCES orders (id),
  account_id BIGINT NOT NULL REFERENCES account (id),
  distance_id BIGINT NOT NULL REFERENCES distance (id),
  status TEXT NOT NULL CHECK (status IN ('active', 'used', 'expired')),
  expires_at TIMESTAMPTZ NOT NULL
);
CREATE UNIQUE INDEX one_active_hold_per_account ON hold (account_id) WHERE status = 'active';
CREATE INDEX active_holds_by_expiry ON hold (expires_at) WHERE status = 'active';
CREATE INDEX hold_order ON hold (order_id);
```

- [ ] **Step 4: Run `make migrate && make test`.** Expected: PASS.

- [ ] **Step 5: Commit** `feat: schema with capacity and hold constraints`

---

### Task 3: Events and the spot counter

**Files:**
- Create: `backend/src/Events/SpotCounter.php`, `EventCatalog.php`, `EventSummary.php`, `EventDetails.php`, `DistanceForHold.php`, `EventController.php`
- Test: `backend/tests/Events/SpotCounterTest.php`, `backend/tests/Events/EventApiTest.php`

**Interfaces:**
- Produces `SpotCounter`:
  - `takeSpot(int $distanceId): bool` (true if a spot was taken; runs in the caller's transaction)
  - `releaseSpot(int $distanceId): void` (throws `LogicException` if the count is already 0)
  - `allTaken(): array` (distance ID => spots taken)
- Produces `EventCatalog`:
  - `listPublished(): array` of `EventSummary`
  - `findPublished(int $eventId): ?EventDetails`
  - `distanceForHold(int $distanceId): ?DistanceForHold` (null when missing or in a draft event)
- `DistanceForHold` is readonly: `int $id, int $priceCents, DateTimeImmutable $opensAt, DateTimeImmutable $closesAt`

- [ ] **Step 1: Write the failing tests**

```php
public function testTakesSpotsUntilCapacity(): void
{
    $id = $this->fixtures->distance($this->fixtures->event(), capacity: 2);
    self::assertTrue($this->counter->takeSpot($id));
    self::assertTrue($this->counter->takeSpot($id));
    self::assertFalse($this->counter->takeSpot($id));
    self::assertSame(2, $this->counter->allTaken()[$id]);
}
```

Also:
- `testReleasedSpotCanBeTakenAgain`
- `testReleasingBelowZeroThrows`
- `testListShowsOnlyPublishedEvents`
- `testDraftEventReturns404`
- `testEventShowsSpotsLeft`: capacity 10 with 4 taken gives `"spotsLeft": 6`

- [ ] **Step 2: Run `make test`.** Expected: FAIL, classes don't exist.

- [ ] **Step 3: Implement `SpotCounter`**

`takeSpot` is this statement and nothing else. It returns whether exactly one row changed. It never reads the count first.

```sql
UPDATE distance SET spots_taken = spots_taken + 1 WHERE id = :id AND spots_taken < capacity
```

- [ ] **Step 4: Implement the catalog and endpoints**

`GET /events` returns `[{id, name, location, eventDate, timeZone, opensAt, closesAt}]`. `GET /events/{id}` adds `description` and `distances: [{id, name, priceCents, capacity, spotsLeft}]`, or returns 404 `not_found`. Both are public.

- [ ] **Step 5: Run `make test`.** Expected: PASS.

- [ ] **Step 6: Commit** `feat: browse events and count spots`

---

### Task 4: Accounts and sign-in

**Files:**
- Create: `backend/src/Accounts/AccountRepository.php`, `AccountUser.php`, `AccountUserProvider.php`, `AccountController.php`, a migration for `sessions`
- Modify: `backend/config/packages/security.yaml`, `backend/config/packages/framework.yaml`
- Test: `backend/tests/Accounts/AccountApiTest.php`

**Interfaces:**
- Produces: `AccountUser implements UserInterface, PasswordAuthenticatedUserInterface` with `public readonly int $id`. Controllers receive it through `#[CurrentUser]`.
- Produces: roles `ROLE_RUNNER` and `ROLE_ORGANIZER`.
- Produces: `POST /accounts` `{email, password, role}`; `POST /sessions` `{email, password}`; `DELETE /sessions`.

- [ ] **Step 1: Write the failing tests**

| Test | Expected |
|---|---|
| `testCreatesAccount` | 201 and `{id, email, role}`, with no password in the body |
| `testRejectsEmailInDifferentCase` | 409 `email_taken` |
| `testRejectsInvalidInput` (bad email, password under 12 characters, unknown role, malformed JSON) | 422 `invalid_request` |
| `testSignsInAndOut` | 204, then 204 |
| `testWrongPasswordAndUnknownEmailLookTheSame` | 401 `invalid_credentials` for both |
| `testPasswordIsStoredHashed` | stored value differs from the password and `password_verify` succeeds |

- [ ] **Step 2: Run `make test`.** Expected: FAIL with 404s.

- [ ] **Step 3: Implement**

Use Symfony's `json_login` authenticator on `/sessions`, and the `auto` password hasher. Requests without a session to a protected path return 401 `not_signed_in`. The cookie is `HttpOnly` and `SameSite=Lax`.

- [ ] **Step 4: Store sessions in PostgreSQL**

Configure `PdoSessionHandler` with table `sessions` and `lock_mode: 0`. Two details matter:
- Its default lock mode keeps a transaction open for the whole request. Sessions here hold only the user's identity, so locking isn't needed.
- It opens its own connection. With 20 PHP workers, expect up to 40 connections.

- [ ] **Step 5: Run `make test`.** Expected: PASS. The test environment uses mock sessions, so also check the real store:

```bash
curl -s -X POST localhost:8080/accounts -H 'Content-Type: application/json' -d '{"email":"ana@example.com","password":"correct-horse-1","role":"runner"}'
curl -s -i -X POST localhost:8080/sessions -H 'Content-Type: application/json' -d '{"email":"ana@example.com","password":"correct-horse-1"}'
docker compose exec db psql -U app -d app -c 'SELECT count(*) FROM sessions'
```

Expected: a `Set-Cookie` header, and a count of at least 1.

- [ ] **Step 6: Commit** `feat: accounts and sign-in`

---

### Task 5: Holding a spot

**Files:**
- Create: `backend/src/Registration/HoldService.php`, `HoldExpirer.php`, `HoldOutcome.php`, `HoldResult.php`, `HoldView.php`, `OrderReader.php`, `HoldController.php`, `OrderController.php`, `CreateHoldCommand.php`
- Test: `backend/tests/Registration/HoldServiceTest.php`, `HoldApiTest.php`, `HoldConcurrencyTest.php`

**Interfaces:**
- Consumes: `SpotCounter::takeSpot`, `SpotCounter::releaseSpot`, `EventCatalog::distanceForHold`, `AccountUser::$id`, `ClockInterface`
- Produces:
  - `HoldService::startHold(int $accountId, int $distanceId): HoldResult`
  - `HoldResult` readonly: `HoldOutcome $outcome, ?HoldView $hold`
  - `enum HoldOutcome { Created; Existing; SoldOut; RegistrationClosed; HoldExists; NotFound }`
  - `HoldView` readonly: `int $orderId, int $distanceId, int $priceCents, DateTimeImmutable $expiresAt`
  - `HoldExpirer::expire(int $holdId): bool` (true if this call expired it)
  - `HoldExpirer::expireOverdueForAccount(int $accountId): void`
  - Console command `app:hold:create <accountId> <distanceId>`, which prints the outcome name

- [ ] **Step 1: Write the failing service tests** (with `MockClock`)

| Test | Expected |
|---|---|
| `testCreatesHoldForTenMinutes` | `Created`; `expiresAt` is now + 600 seconds; order `open`; count is 1 |
| `testLocksInThePrice` | changing the distance price later leaves the order price unchanged |
| `testRepeatingReturnsTheSameHold` | `Existing`, same `orderId`, count still 1 |
| `testSecondDistanceIsRefused` | `HoldExists`; the other distance's count is 0 |
| `testSoldOutLeavesNothingBehind` | `SoldOut`; no new rows in `orders` or `hold` |
| `testUnknownOrDraftDistance` | `NotFound` |
| `testRegistrationWindowEdges` | open at exactly `opens_at`; `RegistrationClosed` one second before it and at exactly `closes_at` |
| `testOverdueHoldDoesNotBlockANewOne` | after 10 minutes with no worker running: `Created`, a new `orderId`, count is 1 |
| `testExpiringTwiceReleasesOnce` | `expire` returns true, then false; the count drops by exactly 1 |

- [ ] **Step 2: Write the failing concurrency test**

```php
public function testParallelRunnersNeverOversell(): void
{
    $distanceId = $this->fixtures->distance($this->fixtures->event(), capacity: 5);
    $processes = [];
    for ($i = 0; $i < 30; $i++) {
        $accountId = $this->fixtures->account("runner{$i}@example.com");
        $processes[] = new Process(['php', 'bin/console', 'app:hold:create', (string) $accountId, (string) $distanceId, '--env=test']);
    }
    foreach ($processes as $process) { $process->start(); }
    foreach ($processes as $process) { $process->wait(); }

    $outcomes = array_count_values(array_map(fn (Process $p) => trim($p->getOutput()), $processes));
    self::assertSame(['Created' => 5, 'SoldOut' => 25], [
        'Created' => $outcomes['Created'] ?? 0,
        'SoldOut' => $outcomes['SoldOut'] ?? 0,
    ]);
}
```

Add `testSameRunnerInParallelGetsOneHold`: 10 processes for one account and distance leave 1 active hold and a count of 1, and every process prints `Created` or `Existing`.

- [ ] **Step 3: Run `make test`.** Expected: FAIL, classes don't exist.

- [ ] **Step 4: Implement `HoldExpirer::expire`**

One transaction: `UPDATE hold SET status = 'expired' WHERE id = :id AND status = 'active' AND expires_at <= :now RETURNING order_id, distance_id`. If no row returns, stop and return false. Otherwise mark the order `expired`, then call `releaseSpot` last.

- [ ] **Step 5: Implement `HoldService::startHold`**

The order matters:

1. Look up the distance: `NotFound`, or `RegistrationClosed` outside `opens_at <= now < closes_at`.
2. Call `expireOverdueForAccount`, in its own transaction. Combining it with step 4 would lock two `distance` rows in one transaction and allow deadlocks.
3. If the account has an active hold, return `Existing` (same distance) or `HoldExists`.
4. In one transaction: insert the order, insert the hold, then call `takeSpot` **last**, so the shared row stays locked briefly. If it returns false, roll back and return `SoldOut`.
5. On `UniqueConstraintViolationException` from `one_active_hold_per_account`, roll back and answer as in step 3.

- [ ] **Step 6: Run the service and concurrency tests.** Expected: PASS. Run the concurrency tests 10 times; all must pass.

- [ ] **Step 7: Write the failing API tests**

| Request | Expected |
|---|---|
| `POST /holds` `{distanceId}` | 201 and `{orderId, distanceId, priceCents, expiresAt}` |
| Repeated | 200, same body |
| Sold out, closed, or holding elsewhere | 409 `sold_out`, `registration_closed` or `hold_exists` |
| Unknown distance | 404 `not_found` |
| Not signed in | 401 `not_signed_in` |
| Signed in as an organizer | 403 `forbidden` |
| `distanceId` missing or not an integer | 422 `invalid_request` |
| `GET /orders/{id}` as its owner | 200 and `{id, status, priceCents, hold: {distanceId, status, expiresAt}}` |
| `GET /orders/{id}` as another runner | 404 `not_found` |

- [ ] **Step 8: Implement the controllers, then run `make test`.** Expected: PASS.

- [ ] **Step 9: Commit** `feat: hold a spot without overselling`

---

### Task 6: Background worker

**Files:**
- Create: `backend/src/Registration/CounterCheck.php`, `CounterDifference.php`, `WorkerCommand.php`
- Modify: `backend/src/Registration/HoldExpirer.php`, `compose.yaml` (add `worker`)
- Test: `backend/tests/Registration/WorkerTest.php`

**Interfaces:**
- Consumes: `HoldExpirer::expire`, `SpotCounter::allTaken`
- Produces:
  - `HoldExpirer::expireOverdue(int $limit = 500): int` (number expired)
  - `CounterCheck::differences(): array` of `CounterDifference(int $distanceId, int $counter, int $actual)`
  - Console commands `app:worker` and `app:counter:check` (exit code 1 when there is a difference)

- [ ] **Step 1: Write the failing tests**

- `testExpiresOnlyOverdueHolds`: with 2 overdue and 1 current, returns 2 and the count drops by 2
- `testOneFailureDoesNotStopTheRest`: set one distance's count to 0 so its release throws; the other overdue hold still expires, and the failure is logged
- `testCounterCheckFindsDrift`: adding 1 to `spots_taken` by hand gives one `CounterDifference`
- `testCounterCheckIsCleanAfterHoldAndExpiry`: returns an empty array

- [ ] **Step 2: Run `make test`.** Expected: FAIL.

- [ ] **Step 3: Implement**

`expireOverdue` selects overdue IDs, oldest first, then calls `expire` for each in its own short transaction. In this plan, `CounterCheck` compares the counter with active holds; plan 2 adds confirmed registrations. It must compare both numbers from one repeatable-read transaction, or it will report false differences during a rush.

`app:worker` loops until it receives SIGTERM: expire holds every 10 seconds, check the counter every 60 seconds and log each difference as an error. It finishes the current job before stopping. An exception in one job is logged and doesn't end the loop.

- [ ] **Step 4: Add the `worker` service.** Same image as `app`, command `php bin/console app:worker`, `restart: unless-stopped`.

- [ ] **Step 5: Run `make test`.** Expected: PASS.

- [ ] **Step 6: Check recovery by hand.** Create a hold, run `docker compose stop worker`, set its `expires_at` to the past with `psql`, then run `docker compose start worker`. Expected: within 15 seconds the hold is `expired` and `spots_taken` is back to 0.

- [ ] **Step 7: Commit** `feat: worker expires holds and checks the counter`

---

### Task 7: First load test

**Files:**
- Create: `compose.loadtest.yaml`, `backend/src/Shared/LoadTestPrepareCommand.php`, `loadtest/rush.js`, `loadtest/lock-waits.sh`, `loadtest/results/README.md`
- Modify: `Makefile` (add `loadtest`), `.gitignore` (ignore `loadtest/sessions.json`)

**Interfaces:**
- Consumes: `POST /sessions`, `GET /events/{id}`, `POST /holds`, `app:counter:check`
- Produces: `make loadtest`, with optional `RUNNERS` (5000), `SPOTS` (500) and `ARRIVAL_SECONDS` (60)

- [ ] **Step 1: Add a `loadtest` environment**

Like production (debug off, compiled container), but with its own database and the cheapest password hashing cost. It must refuse to run in any other environment.

- [ ] **Step 2: Implement `app:loadtest:prepare --runners --spots`**

It empties the load test database, creates one published event with one distance, creates the runners, signs each in over HTTP (50 at a time), and writes `loadtest/sessions.json`: `{"eventId", "distanceId", "cookies": []}`. Signing in beforehand keeps password hashing out of the results.

- [ ] **Step 3: Write `loadtest/rush.js`**

- Load the cookies with `SharedArray`, so they aren't copied for every virtual user.
- Use the `constant-arrival-rate` executor: `rate: RUNNERS`, `timeUnit` and `duration` both `ARRIVAL_SECONDS`, `preAllocatedVUs: 500`, `maxVUs: 5000`.
- Each iteration picks its own cookie by `exec.scenario.iterationInTest`, gets the event, then posts the hold.
- Treat 200, 201 and 409 as expected, using `http.setResponseCallback`.
- Count `holds_created` and `sold_out`.

Thresholds:

```js
thresholds: {
  'http_req_duration{name:event}': ['p(95)<1000'],
  'http_req_duration{name:hold}': ['p(95)<1000'],
  http_req_failed: ['rate<0.01'],
  holds_created: [`count==${SPOTS}`],
  dropped_iterations: ['count==0'],
}
```

- [ ] **Step 4: Write `loadtest/lock-waits.sh`**

Once per second, record how many `pg_stat_activity` sessions have `wait_event_type = 'Lock'`, and the total number of connections.

- [ ] **Step 5: Wire up `make loadtest`**

Prepare, start the lock sampler, run k6 in Docker, then run `app:counter:check`. Fail if either k6 or the counter check fails.

- [ ] **Step 6: Run a small one: `make loadtest RUNNERS=200 SPOTS=20 ARRIVAL_SECONDS=5`.** Expected: exactly 20 holds, 180 sold out, and a clean counter check.

- [ ] **Step 7: Run the real one, `make loadtest`, three times.** Expected: exactly 500 holds and a clean counter check every time. **If either is wrong, stop and fix it.** If only latency or errors miss the target, that is a finding, not a failure of this plan.

- [ ] **Step 8: Run a harder one: `make loadtest ARRIVAL_SECONDS=5`.** Record where it starts to struggle.

- [ ] **Step 9: Record the baseline in `loadtest/results/2026-xx-xx-baseline.md`**

Include the computer's processor and memory, the settings, 95th percentile latency per endpoint, error rate, peak lock waits, peak connections, and the top 5 queries by total time from `pg_stat_statements`. Finish with one sentence naming the largest bottleneck and the evidence for it.

- [ ] **Step 10: Commit** `test: registration rush baseline`

---

## After This Plan

Use the baseline to choose one change, make it, and run the same test again. Likely candidates:

1. **Check for "sold out" before inserting anything.** Currently, 4,500 of 5,000 runners insert two rows and roll them back.
2. **Change the number of PHP workers.** More isn't always faster, because they compete for the same row and processor.
3. **Compare with one row per spot** (option C in D-6).

Record the result in the decision log either way.
