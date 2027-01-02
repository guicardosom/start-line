# Payment Pool Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A slow payment provider slows down only payments: event pages and holds stay within 1 second, and every payment is answered within 10 seconds when the provider takes 2.

**Architecture:** nginx sends the payment URL to a second PHP-FPM pool with 30 workers in the same container. The payment controller closes the session before it starts the payment, so a waiting payment holds one database connection. nginx's own 502 and 504 on that URL become JSON that says how to retry.

**Tech Stack:** PHP 8.5 with PHP-FPM, Symfony 7.4, nginx 1.30, PostgreSQL 18, PHPUnit, k6, bash, Docker Compose.

**Spec:** `docs/superpowers/specs/2027-01-02-payment-pool-design.md`. Written against `main` at `d64dae4`.

## Global Constraints

- `CLAUDE.md` applies, above all: work on `feat/payment-pool`; test first; `make test` passes and its output is shown; comments follow `docs/code-comments.md`; don't push, merge or rewrite history without asking.
- `www` pool: 20 workers, port 9000. `payments` pool: 30 workers, port 9001. `max_connections` stays 100 in the normal stack.
- `fastcgi_read_timeout` for the payment URL is 60 seconds, written out.
- The body of nginx's 502 and 504 on the payment URL, exactly: `{"error":"payment_result_unknown","message":"Retry with the same Idempotency-Key. You will not be charged twice."}`
- **Stop and show Gui the numbers, changing nothing else, if** in Task 4 a payment takes over 10 seconds, the peak reaches 97 connections, or a connection is refused.
- Load tests run one at a time, with nothing else running.

## Review Focus

1. A runner signs out in another tab while paying: they stay signed out (Task 2).
2. A payment is charged after nginx gave up, and the runner retries while the first request is still queued: one charge, and the real result (Task 3).
3. PHP dies after the charge: JSON 502, and a retry with the same key answers 202 without a second charge (Task 3).
4. `/index.php/orders/1/payments` reaches the same route: it uses the payment pool too (Task 3).
5. The payment pool is full: an event page still answers within a second (Task 3).

## Files

| File | Change |
| --- | --- |
| `loadtest/rush.js`, `run.sh`, `common.sh`, `lock-waits.sh`, `compose.loadtest.yaml`, `compose.yaml` | Measure payments and connections; enough stand-in processes |
| `backend/src/Registration/PaymentController.php` | Closes the session |
| `backend/tests/Support/WebServer.php`, `backend/tests/Registration/PaymentSessionTest.php` | Real sessions over real HTTP |
| `docker/php/fpm-pool.conf`, `docker/nginx/default.conf` | The pool, its route and the JSON errors |
| `docker/tests/payment-pool.sh`, `docker/tests/fpm-one-payment-worker.conf`, `Makefile` | Tests through the real nginx and PHP-FPM |
| `docs/*`, `README.md`, `loadtest/results/` | Requirement, decisions, results |

---

### Task 1: Measure the starting point

**Files:** Modify `loadtest/rush.js`, `loadtest/run.sh`, `loadtest/common.sh`, `loadtest/lock-waits.sh`, `compose.loadtest.yaml`, `compose.yaml`, `loadtest/results/README.md`. Create `loadtest/results/2027-01-02-payment-pool.md`.

**Produces:** in `summary.txt`, the lines `peak connections: <n>` and `refused connections: <n>`; a k6 threshold on `payment_duration`.

- [ ] **Step 1: Give the stand-in enough processes.** `PHP_CLI_SERVER_WORKERS` becomes `"60"` for `payments-loadtest` and for `payments` in `compose.yaml`. Correct the comment that says one per PHP-FPM worker: it must exceed the payments in progress at once, including calls the app has given up on (30 workers, 5 s each, 8 s in the stand-in: 48).
- [ ] **Step 2: Add the threshold** `payment_duration: ['max<10000']` (NFR-17) when `PAY` is on and `THINK_SECONDS >= 30`. With less time over the form the requirement doesn't apply.
- [ ] **Step 3: Sample connections 5 times a second** (`\watch 0.2`), and correct "once a second" in `lock-waits.sh` and the results README.
- [ ] **Step 4: Count refused connections.** After the rush, count the lines in the `db` log since `$started` that match `too many clients already|remaining connection slots`, and print `refused connections: <n>`. The run fails if it isn't 0.
- [ ] **Step 5: Check that the count works** with a short run that must be refused: `make loadtest RUNNERS=200 SPOTS=100 ARRIVAL_SECONDS=5 WORKERS=20 MAX_CONNECTIONS=20 PAY=1`. Expected: it fails, with more than 0 refused. If preparing the data already fails, raise `MAX_CONNECTIONS` until only the rush is refused.
- [ ] **Step 6: Commit,** then run this 3 times on this commit:
  `make loadtest WORKERS=20 MAX_CONNECTIONS=100 PAY=1 TOKEN=tok_slow`
  Expected: it **fails** on latency, with event and hold p95 and payments at about 18 to 21 seconds. This is the failing test for Task 3.
- [ ] **Step 7: Record the three runs** under "Before" in the results file: p95 of event, hold and payment, the longest payment, requests over 1 s, peak connections, refused connections, confirmed registrations. Commit.

### Task 2: Close the session before paying

**Files:** Create `backend/tests/Support/WebServer.php`, `backend/tests/Registration/PaymentSessionTest.php`. Modify `backend/src/Registration/PaymentController.php`, `docs/decisions.md`, `docs/design.md`.

The normal API tests use a fake session and share one database connection, so they can't show any of this.

**Produces:** `WebServer::start(string $databaseUrl): self`, `->url: string`, `->stop(): void`.

- [ ] **Step 1: Write `WebServer`.** It runs `php -S 127.0.0.1:<free port> -t public public/index.php` with Symfony's `Process` and waits until the port answers. Environment: `APP_ENV=dev`, the given `DATABASE_URL`, `DATABASE_PERSISTENT=0`, `PHP_CLI_SERVER_WORKERS=2`, and `SYMFONY_DOTENV_VARS=false`. `dev` has the real session handler and provider. `false` removes a variable: inherited from PHPUnit, it would let the `.env` files override the others.
- [ ] **Step 2: Write the failing tests.** The setup makes an event with `Fixtures`, then signs up, signs in and takes a hold over HTTP. `HttpBrowser` plays the browser, because it keeps cookies. The payment is sent with `HttpClient`, which doesn't wait, and its `Set-Cookie` headers go into the browser's cookie jar when it is answered. It uses `tok_slow` on the real stand-in. "While waiting" means: once `payments` has a `pending` row.

| Test | Asserts |
| --- | --- |
| `testAWaitingPaymentHoldsOneConnection` | While waiting, the server has 1 connection to the test database in `pg_stat_activity`. Fails now with 2 |
| `testARunnerIsStillSignedInAfterPaying` | 200 `confirmed`; then `GET /registrations` is 200 with the new registration. A session cookie in the answer, if any, has the same ID and is `HttpOnly` and `SameSite=Lax` |
| `testPayingExtendsTheSession` | With `sess_lifetime` set to 60 seconds ahead before paying, it is 7200 seconds ahead afterwards (within 5) |
| `testSigningOutWhilePayingStaysSignedOut` | `DELETE /sessions` while waiting is 204; the payment is still 200; then `GET /registrations` is 401 and `sessions` is empty |

- [ ] **Step 3: Run them:** `docker compose exec app php bin/phpunit --filter PaymentSessionTest`. Expected: the first fails, the other three pass. They guard what Step 4 could break.
- [ ] **Step 4: Close the session** in `PaymentController::pay()`, after validation and before `$this->checkout->pay()`:

```php
// A payment can wait seconds for the provider, and the session has a database connection
// of its own. Closing it here also extends the sign-in by 2 hours, as on every request.
$request->getSession()->save();
// Symfony would write the signed-in user to the session again with the response. If the
// runner signed out meanwhile, that would make a new session and sign them back in. It
// skips the write without this attribute, which is internal to Symfony (D-37).
$request->attributes->remove('_security_firewall_run');
```

  Add `@see \App\Tests\Registration\PaymentSessionTest::testSigningOutWhilePayingStaysSignedOut()` to the method's docblock.
- [ ] **Step 5: Show that the sign-out test guards it.** Without the `remove()` line, `testSigningOutWhilePayingStaysSignedOut` must fail. Put the line back: all four pass.
- [ ] **Step 6: Record D-37, "Close the session before calling the provider",** from the design document: alternatives (let Symfony reopen it; raise `max_connections`), why, cost (relies on an internal attribute), revisit when (Symfony changes it, or `max_connections` can grow). Add it to the summary table, and describe it in `docs/design.md` at the payment steps and the connection rules.
- [ ] **Step 7: Run `make test`, show the output, commit.**

### Task 3: The pool, its route and the JSON errors

**Files:** Create `docker/tests/payment-pool.sh`, `docker/tests/fpm-one-payment-worker.conf`. Modify `docker/php/fpm-pool.conf`, `docker/nginx/default.conf`, `Makefile`, `loadtest/common.sh`, `compose.loadtest.yaml`, `docs/requirements.md`, `docs/design.md`.

- [ ] **Step 1: Write `payment-pool.sh`.** It starts its own PHP-FPM, nginx and payment stand-in with `docker run` on a network of its own, and uses its own database, `app_pool_loadtest`, on the normal `db`. `trap ... EXIT` removes all of it. Details that matter:
  - PHP-FPM has the network alias `app`, also joins the Compose network to reach `db`, and runs with `APP_ENV=loadtest` and its own empty `/app/var` (`--tmpfs`), so it never touches the load test's cache.
  - `fpm-one-payment-worker.conf`, mounted as `zz-edge.conf`, sets `pm.max_children = 1` for `[payments]`.
  - nginx uses a copy of the real `default.conf` with `fastcgi_read_timeout 60s` replaced by `3s`. The script fails if that text isn't there to replace.
  - `app:loadtest:prepare` makes the runners and their session cookies.
  - Each check prints `ok` or `FAILED` like `crash-test.sh`, and any failure makes the script exit with 1.
- [ ] **Step 2: Write the checks:**

| Scenario | Expected |
| --- | --- |
| Runner A pays with `tok_slow`, and runner B 0.2 s later, with one payment worker | While both wait, `GET /events/{id}` is 200 within 1 s. A gets 200. B gets **504** after 3 s with the exact JSON body |
| B sends the same request again at once | 200 `confirmed`. The stand-in has 2 charges, and the database 2 payments and 2 registrations |
| Runner C pays with `tok_slow`. When the stand-in's charges go up, `kill -9` the `payments` worker | C gets **502** with the exact JSON body |
| C sends the same request again | 202 `pending`. Still 3 charges |
| PHP-FPM no longer runs, but its address still refuses connections | `POST /orders/1/payments` and `POST /index.php/orders/1/payments`: 502 with the JSON body. `GET /events/1`: 502 without `payment_result_unknown` |

  For the last one, keep the container alive without PHP-FPM: start it with a shell as its main process. A stopped container's address doesn't answer at all, so nginx waits a minute instead of failing.
- [ ] **Step 3: Add it to `make test`,** before PHPUnit. Run `bash docker/tests/payment-pool.sh`. Expected: it fails, because there is no `payments` pool and nothing to replace in `default.conf`.
- [ ] **Step 4: Add the pool** to `fpm-pool.conf`: `listen = 9001`, `pm = static`, `pm.max_children = 30`, `env[DATABASE_PERSISTENT] = 1`, and the four settings that the PHP image gives only to `www`: `access.log = /proc/self/fd/2`, `clear_env = no`, `catch_workers_output = yes`, `decorate_workers_output = no`. Say in a comment why they are repeated: without `clear_env = no` the pool wouldn't see `APP_ENV` or any other container variable.
- [ ] **Step 5: Add the route** to `default.conf`: `location ~ ^(/index\.php)?/orders/[0-9]+/payments$`, to `app:9001`, with the same FastCGI parameters as the main location, `fastcgi_read_timeout 60s`, and `error_page 502 @payment_502; error_page 504 @payment_504;`. The two named locations return their own status with the JSON body. Comment that the payment may still be charged after the 504. Don't use `fastcgi_intercept_errors`: it would replace the app's own answers.
- [ ] **Step 6: Run the script again.** Expected: every check passes, in under a minute.
- [ ] **Step 7: Update the load test's settings check.** `check_settings` also counts `php-fpm: pool payments` and expects 30. The default `MAX_CONNECTIONS` goes from 150 to 200 in `Makefile`, `common.sh` and `compose.loadtest.yaml`, because the default 60 `www` workers plus 30 no longer fit. The runs in this plan set 100 themselves.
- [ ] **Step 8: Update the docs.** `requirements.md`: add NFR-17, "During the rush in NFR-4, when runners take up to 30 seconds to fill in the form and the provider answers in 2 seconds, every payment request is answered within 10 seconds", and add it to what AT-1 proves. `design.md`: the two pools, the 502 and 504 answers in the payment table, and that retrying with the same key is safe.
- [ ] **Step 9: Run `make up` and `make test`, show the output, commit.**

### Task 4: Measure again and record the result

**Files:** Modify `loadtest/results/2027-01-02-payment-pool.md`, `docs/decisions.md`, `docs/design.md`, `docs/follow-ups.md`, `README.md`.

- [ ] **Step 1: Run the same test 3 times:** `make loadtest WORKERS=20 MAX_CONNECTIONS=100 PAY=1 TOKEN=tok_slow`. Expected: it passes, with event and hold p95 under 1 second, the longest payment under 10, a peak under 97 connections, none refused, and 500 confirmed. **If a stop condition is met, stop here** and show the numbers.
- [ ] **Step 2: Run once with `TOKEN=tok_ok`.** Expected: event and hold p95 about as before the change (4 and 12 ms).
- [ ] **Step 3: Run once with `TOKEN=tok_timeout`:** the provider charges, but answers too late, and answers `close` at once. Expected: the longest payment is about 55 seconds, every payment is settled within 5 minutes, and k6's payment threshold fails. That failure is expected and recorded: NFR-17 is about a 2-second provider.
- [ ] **Step 4: Run `make crashtest` and `make abandontest` once each.** Expected: both pass.
- [ ] **Step 5: Record the results** next to "Before", with the simulation's estimates beside what was measured.
- [ ] **Step 6: Update the docs.**
  - D-36: built, with the measured numbers, 30 workers and the real cost in connections. D-7: one line that points to it.
  - `design.md`, Risks: slow payments no longer use up all workers. Add the slow-provider limit from the design document: the table, holds that end after 12 minutes, resold spots and refunds.
  - `follow-ups.md`: several copies of `worker-external`, with its effect on emails and connections, and the 15-second email claim that must be lengthened first.
  - `README.md`: the new load test numbers and "A slow provider misses the target".
- [ ] **Step 7: Run `make test`, show the output, commit.** Then stop: show Gui the before and after, and ask before pushing.
