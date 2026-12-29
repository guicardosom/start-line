# Race registration platform: software design document

Dec 27, 2026 · @Gui

## Design at a glance

One Symfony application and one PostgreSQL database handle everything, and a background worker finishes what no user is waiting for. Three ideas keep registrations correct during a rush:

1. **A counter guards capacity.** One conditional update takes a spot or reports “sold out”.
2. **Payment calls happen outside database transactions.** The app records what it is about to do, calls the provider, then records the result.
3. **Unfinished work lives in the database.** A crash loses nothing, because the worker finds the work again.

IDs such as NFR-1 refer to the [requirements](https://claude.ai/artifact/3sGQsMUeRL7cHSkNRWX6Wn), and IDs such as D-6 to the [decision log](https://claude.ai/artifact/RN5JMuEVESZyZBxknCdysq).

## Architecture

The system is a modular monolith that runs as two processes (D-1, D-8). The web app answers requests, and the worker handles work that has no request behind it.

*Diagram: The web app and the worker share one codebase and one database (architecture · two processes, one database, two stand-ins)*

One Symfony codebase\
Browser · React and TypeScript\
Web app · answers runners and organizers · Accounts, Events, Registration, · Payments, Notifications\
Background worker · expires holds, sends emails, · settles payments and refunds\
PostgreSQL · all data and to-dos\
Payment stand-in · can be slow or fail\
Email catcher · shows emails locally

Everything runs in Docker containers on one computer and starts with one command (NFR-15). Version 1 has no cache or separate message queue; either is added only if a load test shows the need.

## Modules

Each module owns its tables. Other modules call its interface and never query its tables directly (NFR-14).

| Module | Owns | Offers to other modules |
| --- | --- | --- |
| Accounts | `accounts`, sessions | Who is signed in, and their role |
| Events | `events`, `distances` | Event details; take a spot; release a spot |
| Registration | `orders`, `holds`, `participants`, `registrations` | Start, finish, expire and cancel a registration |
| Payments | `payments`, `refunds` | Charge, check and refund |
| Notifications | `outbox` | Queue an email |

Registration coordinates the others. Because they share one database, it can finish a payment, confirm a spot and queue an email in a single transaction. Splitting these modules into services would turn that transaction into a multi-step process with undo steps.

## Data model

An order is separate from its hold and its registration, so group checkout can later add several of each to one order.

*Diagram: Every hold and registration draws on one spot count (data model · nine related tables)*

An arrow points from a record to the records that belong to it\
accounts · email, password hash, role\
events · name, date, time zone, · opens, closes, status\
distances · name, price, · capacity, spots\_taken\
orders · price at hold, status\
holds · account, expires at, status\
payments · amount, request key, status\
registrations · status, waiver accepted at\
refunds · amount, request key, status\
participants · added by account, name, · birth date, emergency contact

A tenth table, `outbox`, stores emails waiting to be sent: recipient, message, status, attempts and next attempt time. Two more tables belong to Symfony rather than the application: `sessions` (D-4) and `cache_items`, which holds the sign-in attempt counters (D-15). Prices are stored in cents and times in UTC.

### Rules the database enforces

These hold even if the application code has a bug.

| Rule | How | Protects |
| --- | --- | --- |
| Spots taken stay between 0 and capacity | Check constraint on `distances` | NFR-1 |
| One active hold per account | Unique index on `holds`, active rows only | SYS-2 |
| A hold belongs to the same account as its order | Foreign key from `holds` (order, account) to `orders` | SYS-2 |
| Order prices are not negative | Check constraint on `orders` | RUN-5 |
| One confirmed registration per participant per distance | Unique index on distance, normalized name and birth date, confirmed rows only | SYS-2 |
| A request key is used once | Unique index on `payments` | NFR-2 |
| One pending or paid payment per order | Unique index on `payments`, those rows only | NFR-2 |
| One refund per payment | Unique index on `refunds` | NFR-3 |

### Statuses

| Record | Statuses |
| --- | --- |
| `events` | draft, published |
| `orders` | open, completed, expired, refunded, released |
| `holds` | active, used, expired, released |
| `registrations` | confirmed, cancelled |
| `payments` | pending, paid, failed |
| `refunds` | pending, sent |

## Registration flow

A registration takes three short transactions, with the slow payment call between the second and third.

1. **Hold a spot.** Create the order and the hold, then add 1 to `spots_taken`. If the counter doesn’t change, roll back and answer “sold out”. Before this, the runner’s own overdue hold is expired in a separate transaction: releasing one distance and taking another in the same transaction would lock two `distances` rows, which can deadlock.
2. **Start the payment.** Save the participant and the waiver, check they aren’t already registered for this distance, and save a `pending` payment with its request key.
3. **Call the provider.** Send the same request key. No transaction is open and no rows are locked.
4. **Finish.** Mark the payment `paid` and the hold `used`, create the registration, and add the confirmation email to `outbox`.

The counter update that takes a spot:

```sql
UPDATE distances
SET spots_taken = spots_taken + 1
WHERE id = :id AND spots_taken < capacity;
-- 1 row changed: spot taken. 0 rows: sold out.
```

It runs last in step 1 because every runner competes for that row, so it should stay locked for as short a time as possible.

**Releasing** (RUN-9, D-16) is one transaction: mark the hold `released` if it is the runner’s own, still `active` and not overdue, mark the order `released`, then subtract 1 from `spots_taken`. An overdue hold counts as expired even if the worker hasn’t reached it: the release is refused and the hold is expired there and then. For plan 2: a hold with a pending payment can’t be released, because the charge may still succeed.

**Releasing and expiring can’t both win** either, for the same reason as below.

**Finishing and expiring can’t both win.** Each updates the hold only where its status is still `active`, so the second one changes nothing. If expiry won, the late payment rule applies: take a new spot if one is left, otherwise refund in full (SYS-4).

**Cancelling** is one transaction: mark the registration `cancelled`, create a `pending` refund, queue the email and subtract 1 from `spots_taken`. The worker then sends the refund.

## Background worker

The worker is the same Symfony code started with a different command, in its own container. It looks for work in the database, so it can stop and restart at any time. The intervals are starting values.

| Job | Runs every | What it does |
| --- | --- | --- |
| Expire holds | 10 seconds | Marks overdue holds `expired` and subtracts 1 from `spots_taken` for each |
| Settle payments | 30 seconds | Asks the provider about payments `pending` for over 30 seconds, then finishes or fails them |
| Send refunds | 30 seconds | Sends `pending` refunds, each with its own request key |
| Send emails | 5 seconds | Sends unsent `outbox` rows and retries failures with growing delays |
| Check the counter | 1 minute | Compares `spots_taken` with active holds plus confirmed registrations, and logs any difference |

Every job is safe to repeat, except that a crash at the wrong moment can send an email twice. That is better than never sending it.

So far the worker (`app:worker`) expires holds and checks the counter; the other jobs, and confirmed registrations in the check, come with payments.

- A round expires every hold that was overdue when it started, oldest first, each in its own transaction. It reads them 500 at a time, carrying on after the last one read, so one that fails is logged, tried again next round, and never holds back the others. Holds that fall due during the round wait for the next one, so a round always ends. A large backlog delays the counter check until it is cleared.
- If a connection is lost while a hold is being expired, that hold is logged and the round carries on if the database can be reached again. If it can't, the round ends there, logging that hold and the failed job, not every hold left.
- The check reads both numbers in one repeatable-read transaction, so holds taken during a rush don't look like differences. `app:counter:check` runs it by hand and exits with 1 if there is a difference.
- A job that fails is logged and runs again at its next turn. The database connection is closed after each job, so a database restart between rounds costs no failed job. A connection lost while the expiry job reads its holds, or during the counter check, fails that job, as does a database that stays unreachable; the next job connects afresh.
- On SIGTERM it finishes the hold or job it is on and exits. The PHP image's default stop signal is SIGQUIT, so `compose.yaml` sets SIGTERM for the worker.
- Unlike the web app, it sees code changes only when restarted; `make up` restarts it.

## Failure handling

The hardest failure is a crash after the provider charges the card but before the app records it. The payment is still `pending` in the database, so the worker asks the provider what happened to its request key.

| Provider’s answer | What the system does |
| --- | --- |
| Charged, hold still active | Finishes the registration |
| Charged, hold expired | Takes a new spot if one is left, otherwise refunds in full |
| Declined | Marks the payment `failed`; the runner can retry while the hold lasts |
| Unknown request key | Sends the request again with the same key if the hold is active, otherwise marks it `failed` |

Until the answer arrives, the runner sees “We’re confirming your payment”, never “payment failed”. Opening the order page also triggers the check, so they don’t have to wait for the worker.

| Other failure | What the system does |
| --- | --- |
| Database restarts | Each PHP worker fails one request with 500, then reconnects (D-18) |
| Runner clicks Pay twice | The second request returns the first payment |
| Runner closes the tab | The hold expires and the spot returns |
| Email service is down | Emails wait in `outbox`; registrations continue |
| Worker is down | Registrations continue, but holds, refunds and emails wait until it restarts |
| Same participant is paid for twice at once from two accounts | One is confirmed and the other is refunded |

## API

The React app talks to a JSON API. Paths are a first draft.

| Endpoint | Who | Purpose |
| --- | --- | --- |
| `POST /accounts` | Anyone | Create an account |
| `POST /sessions`, `DELETE /sessions` | Anyone | Sign in and out |
| `GET /events`, `GET /events/{id}` | Anyone | Browse events, prices and spots left |
| `POST /holds` | Runner | Hold a spot in a distance |
| `DELETE /holds/{id}` | Runner | Release their own active hold |
| `GET /orders/{id}` | Runner | See the time left, or the payment and registration status |
| `POST /orders/{id}/payments` | Runner | Send participant details and pay; needs an `Idempotency-Key` header |
| `GET /registrations` | Runner | List the registrations they made |
| `POST /organizer/events`, `PATCH /organizer/events/{id}` | Organizer | Create, edit and publish an event |
| `POST /organizer/events/{id}/distances`, `PATCH /organizer/distances/{id}` | Organizer | Set prices and capacity |
| `GET /organizer/events/{id}/participants` | Organizer | Search participants, or export them as CSV |
| `POST /organizer/registrations/{id}/cancel` | Organizer | Cancel and refund |

Errors are JSON, `{"error": "<code>"}`: 401 `not_signed_in`, 403 `forbidden`, 404 `not_found`, 405 `method_not_allowed`, 413 `payload_too_large` (a body over 1 MB, which nginx answers itself), 422 `invalid_request` (including a body that can’t be read or isn’t JSON) and 500 `internal_error`, which hides the details and logs them.

`POST /accounts` returns 201, or 409 `email_taken`; emails are compared ignoring case, and passwords need at least 12 characters. `POST /sessions` returns 204, or 401 `invalid_credentials`, which doesn’t say whether the email or the password was wrong, or 429 `too_many_attempts` once a limit in NFR-16 is reached (then even the right password is refused until the minute is over).

Some endpoints need careful answers:

- **`POST /holds`** takes `{"distanceId": 1}` and returns 201 with the new hold (`holdId`, `orderId`, `distanceId`, `priceCents`, `expiresAt`), 200 with the same body when repeated, or 409 with a reason: `sold_out`, `registration_closed` or `hold_exists`. An unknown or draft distance is 404 `not_found`.
- **`GET /orders/{id}`** returns `id`, `status`, `priceCents` and `hold` (`holdId`, `distanceId`, `status`, `expiresAt`). Another runner’s order is 404 `not_found`.
- **`DELETE /holds/{id}`** returns 204 once the spot is back. A hold that doesn’t exist, or is another runner’s, is 404 `not_found`. The runner’s own hold that is already released, expired (or overdue) or used is 409 `hold_not_active`, so a second release gets 409.
- **`POST /orders/{id}/payments`** returns 200 when confirmed, 202 while the result is unknown, and 402 when declined.

`POST /holds` checks in this order, and the first match answers:

1. The distance doesn’t exist or is a draft: `not_found`.
2. The account’s overdue hold, if any, is expired now, in its own transaction, without waiting for the worker. A hold that is overdue at this step is expired, not returned. One that runs out in the few milliseconds after it can still be returned, with an `expiresAt` already past; no spot is oversold.
3. The account holds **this** distance: the existing hold (200), **even if registration has closed**. A retry gets the same answer as the request it repeats (SYS-5).
4. Outside `opens_at <= now < closes_at`: `registration_closed`.
5. The account holds **another** distance: `hold_exists`. The hold is not moved or changed, and no spot is taken on the other distance.
6. No spot left: `sold_out`.

So for another distance, `registration_closed` wins over `hold_exists`, and `hold_exists` wins over `sold_out`. If two requests from one account race, the unique index rejects the second one’s hold; it rolls back and answers as in steps 3 to 5. If the hold that blocked it is already gone, it tries once more, and answers `hold_exists` if that happens twice.

## Security

- Sign-in uses a session cookie that scripts can’t read, with sessions stored in PostgreSQL so several copies of the app can share them.
- A session ends after 2 hours without a signed-in request. Each request that reads the signed-in user starts the 2 hours again; requests that don’t (such as the health check) leave it alone. There is no limit on total age. An expired session is rejected at once, though its row is only deleted later, by PHP’s occasional clean-up. Signing in gives the session a new ID, and changing the password signs the account out.
- Web requests reuse their PHP worker’s database connection (D-18). Nothing may leave a `SET` setting or an advisory lock on it, because the next request would inherit it.
- Sign-in attempts are limited with Symfony’s `login_throttling` (NFR-16, D-15). Each attempt is counted before the password is checked and, if it succeeds, given back; success also clears the count for that email and address. So sign-ins still in progress count: more than 5 at once for one account, or more than 25 minus the attempts already counted for one address, are refused. Attempts refused by the email limit also count against the address. The windows are a fixed minute, so up to twice a limit can pass around an edge. A lock per counter keeps parallel attempts from overwriting each other; it is taken on a connection of its own, which closes with the request. The counters are keyed by a hash made with `APP_SECRET`, so no email or address is stored.
- Every organizer query filters by the signed-in organizer, and every order query by the signed-in runner (NFR-10).
- The payment stand-in uses made-up test tokens, so no card number ever reaches the app (NFR-11).

## Observability

Each request gets an ID that appears in every log line it causes, including the worker’s (not yet: the worker’s current jobs have no request behind them). The first metrics to collect are the ones that show where a rush gets stuck:

- Request latency and errors by endpoint
- Holds taken, expired and refused
- Payments by result, and the age of the oldest `pending` one
- Time spent waiting for database locks, and open connections
- Busy PHP workers, unsent emails and pending refunds

## Load testing

k6 simulates the rush on the same computer: 5,000 signed-in runners compete for 500 spots within 60 seconds. `make loadtest` runs it, and the results are in `loadtest/results/`.

- It runs in its own environment, `loadtest` (`compose.loadtest.yaml`): like production (debug off, compiled cache), with the database `app_loadtest` and the cheapest password hashing. It uses 60 PHP workers and `max_connections=150`, where the normal stack has 20 and 100 (`WORKERS` and `MAX_CONNECTIONS` override this), and puts the normal stack back afterwards.
- `app:loadtest:prepare` empties that database, creates one event and the runners, and signs them in beforehand, because hashing thousands of passwords would hide the behaviour being measured. It refuses to run in any other environment.
- It signs in 20 at a time. More than 25 in progress from one address, fewer if some have just failed, would be refused (NFR-16); the limits stay at their defaults.

1. Run the rush against the first version and record latency, errors and lock waits.
2. Check the counter against the real rows after every run (NFR-1).
3. Fix the largest bottleneck, one change at a time, and run it again.
4. Repeat with one row per spot instead of the counter, and compare (D-6).
5. Record each result in the decision log when it confirms or changes a decision.

## Risks

| Risk | Sign to watch for | Likely response |
| --- | --- | --- |
| Runners queue for the counter row | Lock waits grow during the rush | One row per spot, or a waiting room |
| Slow payments use up all PHP workers | Hold requests slow down while the database is idle | Move payment calls to the worker |
| Too many database connections; each PHP worker keeps one open even when idle (D-18) | Connection errors | Limit PHP workers or add a connection pooler. Not in transaction mode (such as PgBouncer’s) while the sign-in limiter uses `pg_advisory_lock`: the lock belongs to the database session, so it can be left held and hang sign-ins (D-15) |
| The counter drifts from the real rows | The counter check logs a difference | Fix the cause, then correct the counter |
| The event page is read far more than it changes | Browse requests dominate database time | Cache it for a few seconds; the counter still decides who gets a spot |
| Response time hints whether an email has an account: an unknown email is answered faster than a wrong password | Timing many sign-ins separates the two | Check a dummy password hash when the email is unknown. Handle later |
| Signup reveals whether an email has an account (409 `email_taken`), and `POST /accounts` has no rate limit while hashing a password on every request (about 0.28 s of CPU), so an anonymous client could use up the CPU and the PHP workers | Many signup requests; CPU and PHP workers busy | Limit it before any public demo |

## Diagrams in text form

**Processes:** browser -> web app -> PostgreSQL. The worker uses the same codebase and database. Both call the payment stand-in; the worker sends to the email catcher.

**Table relationships (one to many):** account -> event -> distance; account -> orders; orders -> hold, registration, payment; payment -> refund; distance -> hold, registration; participant -> registration.

**Registration states:** held -> confirmed (payment succeeds) -> cancelled (organizer cancels, full refund). Held -> expired (time runs out). Held -> released (runner releases it). A late successful payment is confirmed if a spot is left, otherwise refunded. A failed payment can be retried while the hold lasts.
