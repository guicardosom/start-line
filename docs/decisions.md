# Race registration platform: decision log

Dec 27, 2026 · @Gui

## Summary

Thirty-seven decisions shape version 1, and all of them are accepted. The [requirements](https://claude.ai/artifact/3sGQsMUeRL7cHSkNRWX6Wn) say what the system must do, and the [design document](https://claude.ai/artifact/HUhXGSVrKe728Q8JJh1sqL) shows how these decisions fit together.

| ID | Decision | Status | Date |
| --- | --- | --- | --- |
| D-1 | Build a modular monolith | Accepted | Dec 27, 2026 |
| D-2 | Use PHP with Symfony, React with TypeScript, and PostgreSQL | Accepted | Dec 27, 2026 |
| D-3 | Build and load test on a local computer | Accepted | Dec 27, 2026 |
| D-4 | Keep sign-in sessions in PostgreSQL | Accepted | Dec 27, 2026 |
| D-5 | Hold a spot for 10 minutes, then take payment | Accepted | Dec 27, 2026 |
| D-6 | Count spots with one counter per distance | Accepted | Dec 27, 2026 |
| D-7 | Save a pending payment before calling the provider | Accepted | Dec 27, 2026 |
| D-8 | Finish leftover work in a background worker | Accepted | Dec 27, 2026 |
| D-9 | Require an account, with one active hold at a time | Accepted | Dec 27, 2026 |
| D-10 | Register one participant per checkout | Accepted | Dec 27, 2026 |
| D-11 | Always refund cancellations in full | Accepted | Dec 27, 2026 |
| D-12 | Leave the waiting room for a later version | Accepted | Dec 27, 2026 |
| D-13 | Start without a cache | Accepted | Dec 27, 2026 |
| D-14 | Use Doctrine DBAL and Migrations, not the ORM | Accepted | Dec 27, 2026 |
| D-15 | Limit sign-in attempts in the app, counted in PostgreSQL | Accepted | Dec 28, 2026 |
| D-16 | Give a released hold its own status | Accepted | Dec 28, 2026 |
| D-17 | Run the tests in GitHub Actions | Accepted | Dec 29, 2026 |
| D-18 | Keep the web app’s database connection between requests | Accepted | Dec 29, 2026 |
| D-19 | Close an unanswered payment instead of sending it again | Accepted | Jan 1, 2027 |
| D-20 | Make outside calls in their own worker process | Accepted | Jan 1, 2027 |
| D-21 | Copy the participant's name and birth date into `registrations` | Accepted | Jan 1, 2027 |
| D-22 | Ask the provider for results, without webhooks | Accepted | Jan 1, 2027 |
| D-23 | Use our own payment stand-in, behind an interface | Accepted | Jan 1, 2027 |
| D-24 | Reserve the participant when payment starts | Accepted | Jan 1, 2027 |
| D-25 | Let a payment that started in time finish | Accepted | Jan 1, 2027 |
| D-26 | Mark a refused refund `refused` and leave it to a person | Accepted | Jan 1, 2027 |
| D-27 | Mark a refused email `refused` and leave it to a person | Accepted | Jan 1, 2027 |
| D-28 | End a background round after three unanswered calls | Accepted | Jan 1, 2027 |
| D-29 | Wait up to 5 minutes between attempts to send an email | Accepted | Jan 1, 2027 |
| D-30 | Keep request keys out of URLs and logs | Accepted | Jan 1, 2027 |
| D-31 | Answer “pending” when a payment’s result can’t be saved | Accepted | Jan 1, 2027 |
| D-32 | Only log a charge for a payment already marked `failed` | Accepted | Jan 1, 2027 |
| D-33 | Build the mail transport ourselves | Accepted | Jan 1, 2027 |
| D-34 | Keep one participant, and so one registration, per order, in the database | Accepted | Jan 1, 2027 |
| D-35 | Keep emails in the external worker, with no time limit on a round | Accepted | Jan 1, 2027 |
| D-36 | Pay through a separate PHP-FPM pool | Accepted | Jan 1, 2027 |
| D-37 | Close the session before calling the provider | Accepted | Jan 2, 2027 |

## Architecture and stack

### D-1: Build a modular monolith

**Decision:** one application with separate modules, one database, and clear boundaries between modules.

**Alternatives:** microservices from the start, or serverless functions on AWS.

**Why:** holding a spot, confirming a registration and queuing its email can share one database transaction. Several copies of the app can still run behind a load balancer. One developer gains little from services that deploy separately.

**Cost:** less practice with communication between services, and a fault in one module can affect the whole app.

**Revisit when:** load tests show one part slowing another even after adding copies and caching, or practising distributed systems becomes the main goal. Notifications would be the first module to extract, then payments.

The factors that would tip the choice:

| Factor | Favours a monolith | Favours microservices |
| --- | --- | --- |
| Who works on it | One person or a small team | Several teams that block each other’s releases |
| Scaling | Copies of the whole app are enough | One part needs far more, or different, resources |
| Failure | A shared outage is acceptable | One part must keep running when another fails |
| Data | Related data changes together | Parts can safely lag behind each other |
| Boundaries | Still being discovered | Clear and stable |

Building the same features as Go microservices was estimated at 1.5 to 2.5 times the work of a Go monolith. That is a rough judgement, not a measurement.

**Checklist for revisiting this decision.** Each yes needs a specific example; “it might need to scale someday” doesn’t count. If only one part has a real need, extract only that part.

- Will several teams need to release their parts independently?
- Does one part need to scale very differently, making copies of the whole app too wasteful?
- Must a crash or overload in one part never affect the others?
- Does a part need a different language or database, for a concrete reason?
- Are the boundaries between parts clear and unlikely to change?
- Is practising distributed systems the main goal?

### D-2: Use PHP with Symfony, React with TypeScript, and PostgreSQL

**Decision:** Symfony for the backend and worker, React with TypeScript for the frontend, PostgreSQL for all data.

**Alternatives:** Go, which handles many connections cheaply but leaves more to build by hand; or C# with .NET, which is already familiar.

**Why:** a Race Roster job posting for a related role mentions PHP with Symfony, React and TypeScript. The language has little effect on overselling or double charging, which the database prevents.

**Cost:** PHP is new to the developer, and a standard PHP setup ties up one worker process per request.

**Revisit when:** learning the language takes time away from the design work.

### D-3: Build and load test on a local computer

**Decision:** run everything in Docker, simulate runners with k6, and use local stand-ins for payments and email.

**Alternatives:** free hosting plans, which limit usage and may pause an account that exceeds it.

**Why:** it costs nothing, and every part of the system can be observed.

**Cost:** k6 and the app compete for the same processor, so results only compare one version with another. They don’t show production capacity.

**Revisit when:** a public demo is needed.

### D-4: Keep sign-in sessions in PostgreSQL

**Decision:** use a session cookie, with the session stored in the database.

**Alternatives:** signed tokens that need no storage, or sessions in Redis.

**Why:** sessions are easy to end, work across several copies of the app, and add no new service.

**Cost:** an extra database read on each signed-in request.

**Revisit when:** load tests show session reads taking a meaningful share of database time.

### D-13: Start without a cache

**Decision:** version 1 reads everything from PostgreSQL. The event page is the first thing to cache if load tests show the need, starting with Symfony’s built-in cache.

**Alternatives:** add Redis from the start.

**Why:** the event page is a small, simple query, and measuring first will show how much a cache helps.

**Cost:** every page view reaches the database during a rush.

**Revisit when:** browse requests dominate database time. Whether a spot is available, and the status of payments and orders, must never come from a cache.

### D-14: Use Doctrine DBAL and Migrations, not the ORM

**Decision:** write SQL by hand through Doctrine DBAL, and change the schema with Doctrine Migrations. No Doctrine ORM.

**Alternatives:** Doctrine ORM, which maps tables to objects and generates most queries and migrations.

**Why:** reserving a spot depends on the exact SQL and the order of statements in a transaction. Hand-written queries are also easy to see and examine during load tests, and writing them is better practice for a system design interview.

**Cost:** rows are mapped to objects by hand, and migrations are written by hand.

**Revisit when:** building the organizer tools (plan 3), where creating and editing records may make the ORM worth it.

### D-15: Limit sign-in attempts in the app, counted in PostgreSQL

**Decision:** use Symfony’s `login_throttling` with the limits in NFR-16. The counters are stored in the PostgreSQL table `cache_items` through `cache.adapter.doctrine_dbal`, and updated under a PostgreSQL advisory lock, so all copies of the app share them. Emails and addresses are hashed with `APP_SECRET`.

**Alternatives:** no limit; nginx `limit_req`, which can’t tell a failed sign-in from a successful one or see the email; counters in files or in memory, which each copy of the app would keep separately; or Redis, a new service.

**Why:** it slows password guessing without adding a service. The lock is needed: without it, 50 parallel wrong passwords for one account got 11 to 23 password checks instead of 5, and 100 parallel guesses at different emails were never blocked. With it they get exactly 5 and 25.

This relates to D-13 only by name. Symfony’s cache interface is used as storage for the counters. It does not cache application data, or anything that decides spots, payments or orders.

**Cost:** extra database queries and a short lock on every sign-in. Waiting for the lock has no timeout, and each waiting request holds a PHP worker; all sign-ins from one address queue on that address’s lock, so a flood from one address can tie up workers. The lock (`pg_advisory_lock`) belongs to the database session: behind a transaction-mode pooler such as PgBouncer it can be left held and hang sign-ins. Everyone behind one address shares its limit, so one person’s failures can block the others, and attempts refused by the email limit count too: 5 wrong passwords and 20 retries block the address. An attempt counts until it succeeds, so more than 5 successful sign-ins at once to one account are refused, as are more at once from one address than 25 minus the attempts already counted. In a test with 60 PHP workers and 50 sign-ins at a time, about 70% got 429; with the current 20 workers and no earlier failures none did. The 1-minute windows are fixed, so up to twice a limit can pass around an edge. Old counter rows stay in the table until `cache:pool:prune` is run.

**Kept after the first load test (Dec 28, 2026):** the limits are unchanged. The load test signs its 5,000 runners in beforehand, 20 at a time, so none is refused; the rush itself has no sign-ins, so its 60 PHP workers don’t meet these limits.

**Revisit when:** one address needs more than 25 sign-ins at once, which more than 25 PHP workers make possible; a connection pooler is added; requests pile up waiting for the lock; the app runs behind a proxy that hides the runner’s address; real users share an address and get blocked; or guessing spread across many addresses appears.

### D-17: Run the tests in GitHub Actions

**Decision:** every pull request, and every push to `main`, runs `make up` and `make test` on a GitHub-hosted runner.

**Alternatives:** run the tests only on the local computer.

**Why:** it shows that the project starts and passes on a clean machine, without files or volumes left over from development. Standard runners are free for a public repository.

**Cost:** a dependency on GitHub, and a workflow to keep up to date. Load tests stay local (D-3), because shared runners give noisy timings.

**Revisit when:** the repository becomes private and the free minutes run out, or runs become slow or unreliable.

### D-18: Keep the web app’s database connection between requests

**Decision:** each PHP-FPM worker keeps its main database connection open and reuses it (PDO persistent connections). Command-line processes, including the worker and the tests, don’t. The sign-in lock has a separate connection that closes with the request, and the session connection is unchanged.

**Alternatives:** open a connection for every request, as before; make the session connection persistent too, which risks PDO giving both the same connection, so that a session write lands inside a hold’s transaction; or a pooler such as PgBouncer, a new service.

**Why:** in the 5-second rush, p95 fell from about 6.7 to 2.4 s for the event page and from 7.6 to 2.8 s for holds, and connections opened fell from 15,009 to about 5,007 (`loadtest/results/2026-12-29-persistent-connections.md`). The 1-second target is still missed there.

**Cost:** every worker holds a connection even when idle. After a database restart, each worker fails one request before it reconnects. What a request leaves on the connection stays for the next one: PHP rolls back an open transaction, but not `SET` settings or advisory locks, so the app must not leave either there. A sign-in opens a third connection.

**Revisit when:** failed requests after a database restart matter, `max_connections` runs short, or code needs a session-level setting, lock or temporary table.

### D-20: Make outside calls in their own worker process

**Decision:** `app:worker` keeps the database-only jobs. `app:worker:external` settles payments, sends refunds and sends emails.

**Alternatives:** one worker with time limits on each job.

**Why:** a provider that times out blocks a worker for 5 seconds per call. In one process that delays hold expiry, which has 30 seconds (NFR-7).

**Cost:** one more container.

**Revisit when:** the two never compete in practice.

### D-23: Use our own payment stand-in, behind an interface

**Decision:** payments go to a small program we write, in its own container with its own SQLite data. The app reaches it over HTTP through `PaymentProvider`, which has three methods: `charge`, `close` and `refund`. This adds detail to D-3.

**Alternatives:** a real provider's test mode, such as Stripe's; or a fake class inside the app.

**Why:** slow, lost and declined answers can be caused on demand, load tests can send as many payments as they need, and everything runs offline at no cost. A separate process keeps its charges when the app is killed, which a class inside the app can't.

**Cost:** it behaves the way we wrote it, so it can't show how a real provider differs, and it is code to maintain.

**Revisit when:** a public demo or real payments are wanted. A real provider needs a new `PaymentProvider`, its own way to do what `close` does (D-19), and probably webhooks (D-22).

## Registration and payment

### D-5: Hold a spot for 10 minutes, then take payment

**Decision:** starting checkout takes a spot for 10 minutes. If payment succeeds after the hold expired, the runner gets a new spot if one is left, and a full refund if not.

The 10 minutes are not extended while a payment is pending. That keeps a stuck payment from blocking a spot, and the late payment rule covers the runner.

**Changed by D-25:** if a payment is still `pending` after the 10 minutes, the hold is kept until the payment is settled, for 2 minutes at most. The rest of this decision stands.

**Alternatives:** assign the spot only after payment, which is simpler but charges people for a race that has sold out.

**Why:** a runner who pays in time is sure to get in.

**Cost:** abandoned checkouts block spots for up to 10 minutes, and holds need expiry logic.

**Revisit when:** too many holds are abandoned, or late payments turn out to be common.

### D-6: Count spots with one counter per distance

**Decision:** store `spots_taken` on each distance and raise it with one update that succeeds only below capacity.

| Option | Strength | Weakness |
| --- | --- | --- |
| Count holds and registrations | No extra data to keep correct | Two runners can both count 499 and both get in, unless the count is locked |
| **One counter (chosen)** | Simple, and capacity is one number | Runners take turns on one row, and the count can drift |
| One row per spot | Many runners can claim at once, using `SKIP LOCKED` | More rows to manage, and it can say “sold out” while the last spots are only locked |

**Why:** race spots are identical, so nobody needs a particular one. With 500 spots only about 500 updates can succeed, and each one is very short.

**Cost:** the counter must change in the same transaction as the hold or registration. A regular check compares it with the real rows.

**Revisit when:** load tests show runners waiting on the counter row. One row per spot will be tested under the same load for comparison.

**Kept after the first load test** (Dec 28, 2026): lock waits on the counter row were seen in the 5-second rush and cleared after sell-out. We haven't measured how much they add to latency. The comparison with one row per spot is still to be done.

### D-7: Save a pending payment before calling the provider

**Decision:** record a `pending` payment with a unique request key, call the provider with no transaction open, then record the result.

**Alternatives:** call the provider inside a transaction, which keeps rows locked during a slow call and still can’t undo a charge.

**Why:** a database and an outside provider can’t share a transaction. The saved record lets the system find out what happened after a crash, and the key prevents a second charge.

**Cost:** the runner sometimes sees “We’re confirming your payment” before the final result.

**Revisit when:** slow payment calls use up the PHP workers. The calls could then move to the worker.

**Measured on Jan 1, 2027:** slow payment calls do use up the PHP workers. With 20 workers and a provider that answers after 2 seconds, the 95th percentile during the rush was about 18 seconds for the event page and 17 to 18 seconds for holds, against the 1 second of NFR-5. With a provider that answers at once, it was about 4 and 12 milliseconds. No request failed, and all 500 payments ended in a confirmed registration. See `loadtest/results/2027-01-01-payments.md`.

**Settled by D-36 (Jan 2, 2027):** payments have PHP workers of their own, so the calls stay in the web app.

### D-8: Finish leftover work in a background worker

**Decision:** a second process runs the same code to expire holds, settle payments, send refunds and send emails. Its work list is the database.

**Alternatives:** do this work during other users’ requests, which adds load at the busiest moment and never happens if nobody visits.

**Why:** no request arrives when a runner closes the tab, or when the app crashes after a charge.

**Cost:** one more process to run and monitor. Every job must be safe to repeat, and an email may occasionally be sent twice.

**Revisit when:** the worker can’t keep up. A second copy or a message queue would come next.

**Changed by D-20:** split in two. `app:worker` keeps the database-only jobs, and `app:worker:external` makes the outside calls.

### D-16: Give a released hold its own status

**Decision:** a runner can release their own active hold (`DELETE /holds/{id}`). The hold and its order become `released`, and the spot returns in the same transaction.

**Alternatives:** reuse `expired`, which needs no schema change.

**Why:** abandoned checkouts and deliberate releases can then be told apart, for example when deciding whether too many holds are abandoned (D-5).

**Cost:** a migration, and one more status for later code to handle. Rolling the migration back turns `released` into `expired`, so the difference is lost. A hold with a pending payment can’t be released, because the charge may still succeed.

**Revisit when:** nothing uses the difference between `released` and `expired`.

### D-19: Close an unanswered payment instead of sending it again

**Decision:** when a payment has no known result, the worker asks the provider to *close* its request key. The provider answers `charged` or `declined` if it has a result. Otherwise it refuses that key from then on, and the payment is marked `failed`. No answer is never treated as a failure: a payment is `failed` only when the provider declined it or closed it uncharged, and stays `pending` until then.

**Alternatives:** look the key up and resend it if unknown, as the first design did; or mark the payment failed after a timeout, which could charge a runner twice when they retry.

**Why:** after a lookup says "unknown", the original request could still arrive and charge someone whose payment we marked failed. Closing removes that gap. It also means the payment token is never stored.

**Cost:** relies on the provider supporting it, and a runner whose request was lost has to press Pay again.

**Revisit when:** using a real provider, whose own cancel or webhook rules would replace this.

### D-21: Copy the participant's name and birth date into `registrations`

**Decision:** a unique index on distance, normalized name and birth date, for `pending` and `confirmed` registrations, stops the same person being registered twice for a distance (SYS-2). A foreign key to `participants` keeps the copies equal.

**Alternatives:** check only in PHP, which two checkouts at the same moment can both pass; or lock the distance while checking, which makes every runner wait on its row.

**Why:** a PostgreSQL index covers one table, and the distance and the identity are in different ones.

**Cost:** repeated personal data, and correcting a registered person's name or birth date means changing both tables together.

**Revisit when:** organizers can correct participant details (plan 3), or participants get a lasting identity of their own.

### D-22: Ask the provider for results, without webhooks

**Decision:** the worker settles payments that got no answer. The provider doesn't call us.

**Alternatives:** webhooks as well as the worker. They can't replace it, because a webhook can arrive late, twice or never.

**Why:** most payments are answered during the request, and the worker alone settles the rest within the 5 minutes of NFR-3.

**Cost:** a lost answer usually takes 30 to 60 seconds to settle, instead of a second or two.

**Revisit when:** using a real provider, or payment methods that take minutes or days. A webhook would call `RegistrationFinisher::finish`, which is safe to repeat, after checking the signature.

### D-24: Reserve the participant when payment starts

**Decision:** the transaction that saves the `pending` payment also saves a `pending` registration. The unique index of D-21 covers it, so a second checkout for the same person and distance is refused before it is charged. Payment success makes the registration `confirmed`. If the payment fails, or is refunded because the race sold out, the pending row is deleted and the person can be registered again.

**Alternatives:** create the registration only when the payment succeeds, and refund whoever pays second.

**Why:** refusing someone is better than charging and refunding them, and finishing a payment no longer has to handle duplicates.

**Cost:** if a payment's answer is lost, nobody can register that person in that distance until it is settled, usually 30 to 60 seconds, or longer while the provider is down. The row is deleted instead of marked `failed` so a retry can correct the name; the failed attempt stays in `payments`.

**Revisit when:** runners are often refused because of a payment that is still being settled.

### D-25: Let a payment that started in time finish

**Decision:** a runner has 10 minutes to press Pay. If a payment is still `pending` when they run out, the hold is kept until the payment is settled, for 2 minutes at most. No new payment can start after the 10 minutes, so this time is for finishing and not for trying again. This changes part of D-5, which ended the hold at 10 minutes whatever the payment was doing.

**Alternatives:** no extra time, as in D-5; extend the hold for everyone who presses Pay, which also gives time for another attempt; or keep the hold until the payment is settled, with no limit.

**Why:** someone who paid in the last seconds could be charged and then refunded because their spot had gone. Settling an unanswered payment usually takes 30 to 60 seconds, so 2 minutes covers it with a margin. The limit keeps a provider outage from locking spots.

**Cost:** a spot can be blocked for up to 12 minutes. A runner whose last payment fails after the 10 minutes loses the spot. The late payment rule (SYS-4) is still needed when settling takes longer.

**Revisit when:** settling often takes longer than 2 minutes.

### D-26: Mark a refused refund `refused` and leave it to a person

**Decision:** a refund that the provider refuses (404 or 409) gets the status `refused` and is not tried again. The payment check fails while there is one, and the worker keeps reporting how many there are. After a 404, a person fixes the cause and sets it back to `pending`. After a 409, they confirm at the provider that the money went back and mark it `sent`.

**Alternatives:** leave it `pending` and try again every 30 seconds.

**Why:** trying again is unlikely to change the answer and logs an error each time. A separate status shows that money may still be owed.

**Cost:** someone has to act by hand, and a wrong provider address would mark every due refund `refused`.

**Revisit when:** using a real provider, whose refusals may sometimes be temporary.

### D-27: Mark a refused email `refused` and leave it to a person

**Decision:** an email becomes `refused` only when the mail server refuses the recipient (its answer to `RCPT TO`), with an enhanced status code that is about the recipient’s mailbox. If the mailbox doesn’t exist, has moved, is disabled or is full for good (5.1.1, 5.1.2, 5.1.3, 5.1.6, 5.1.10, 5.2.1, 5.2.2), that happens at once. If it is unavailable for now (4.1.1, 4.2.1, 4.2.2), the email is retried, and becomes `refused` if it is more than 24 hours old. Everything else stays `pending` and is retried: a fault in our own setup, such as a sender address the server rejects; a refusal of the content; a refusal without an enhanced code; an address our mailer can’t use; and an unreachable server, so the worker connects before it takes an email. Signup rejects addresses the mailer can’t use. The row is kept, and a person can set it back to `pending`.

**Alternatives:** retry every email for ever; mark every permanent refusal (5xx) `refused`; or give up after a number of attempts, which attempts made during an outage could use up.

**Why:** an address that does not exist stays that way, and endless retries hide it. A fault on our side can be fixed, and then the waiting emails should go out without anyone putting them back.

**Cost:** if a server sends no enhanced code, an email to a mailbox that doesn’t exist is retried for ever. So is one to an address the mailer can’t use, which an account created before signup checked for it can have. So is one to a full mailbox if the server takes the recipient and refuses only after the content. These show only in the log and in the age of the oldest unsent email. A runner whose email is refused is not told.

**Revisit when:** using a real mail service, which reports bounces itself.

### D-28: End a background round after three unanswered calls

**Decision:** when settling payments or sending refunds, a round ends after 3 calls in a row without an answer. It takes only items that were due when it started, so each is tried once at most. A round of emails follows the second rule, and ends as soon as the mail server can’t be reached.

**Alternatives:** end at the first unanswered call, as the plan first said; or never end early.

**Why:** one lost answer does not show that the provider is down, and ending there could delay hundreds of payments past the 5 minutes of NFR-3. Without a cut-off, a slow round can find its first items due again and never end.

**Cost:** with the provider down, a round takes up to 15 seconds instead of 5. Many items that never get an answer still delay the ones behind them.

**Revisit when:** the waiting work keeps growing while the provider is up.

### D-29: Wait up to 5 minutes between attempts to send an email

**Decision:** the wait after a failed attempt doubles from 15 seconds up to 5 minutes. After an outage, waiting emails go out within seconds: the worker connects before it takes an email, so the outage uses up no attempt. Only an email that was cut off while being sent waits, up to 5 minutes.

**Alternatives:** a longest wait of 4 minutes, which would keep every email within 5 minutes.

**Why:** a few seconds over 5 minutes does not matter for a confirmation email.

**Cost:** an email cut off while being sent, just before the server returns, can take slightly longer than 5 minutes.

**Revisit when:** a firm delivery time is required.

### D-30: Keep request keys out of URLs and logs

**Decision:** the key that identifies a charge is sent in the body (`POST /charges/close`), and a payment is saved with `ON CONFLICT (request_key) DO NOTHING`.

**Alternatives:** put the key in the URL and catch the unique violation.

**Why:** URLs appear in access logs and error messages, and PostgreSQL logs the value that broke a constraint.

**Cost:** none of note.

**Revisit when:** a real provider requires the key in the URL.

### D-31: Answer “pending” when a payment’s result can’t be saved

**Decision:** if saving the provider’s answer fails, the request answers 202 and logs the payment’s ID. The worker settles the payment.

**Alternatives:** answer 500.

**Why:** the runner may have been charged, and a 500 reads as a failed payment.

**Cost:** a fault in our code looks like a slow payment to the runner, and shows only in the log.

**Revisit when:** 202 answers rise without the provider being slow.

### D-32: Only log a charge for a payment already marked `failed`

**Decision:** if the provider reports a charge for a payment that is `failed`, log an error and change nothing.

**Alternatives:** refund it automatically.

**Why:** it can happen only if the provider breaks the promise of D-19, so a person should look.

**Cost:** the log line is the only trace, and the payment check does not find it.

**Revisit when:** it happens once.

### D-33: Build the mail transport ourselves

**Decision:** Symfony’s mailer service is off. The app builds the SMTP transport and gives it to the one class that sends email.

**Alternatives:** use `MailerInterface`, Symfony’s usual service.

**Why:** that service keeps every sent message in memory, which grows without limit in a worker. It also offers no setting for the 10-second timeout.

**Cost:** Symfony’s mail events and profiler panel are not available.

**Revisit when:** a Symfony upgrade removes both problems.

### D-34: Keep one participant, and so one registration, per order, in the database

**Decision:** unique constraints and a foreign key on `participants` and `registrations` stop an order having a second participant, or a registration using another order’s participant.

**Alternatives:** check only in PHP.

**Why:** rules that must never break belong in the database. It supports D-10.

**Cost:** group checkout needs a migration that drops the one-per-order constraints.

**Revisit when:** group checkout is built (plan 2b).

### D-35: Keep emails in the external worker, with no time limit on a round

**Decision:** the external worker keeps sending emails, and a round sends every due email.

**Alternatives:** stop a round after about 10 seconds; or give email its own worker process.

**Why:** a round of 500 emails took 22 seconds on Jan 1, 2027 (`loadtest/results/2027-01-01-payments.md`), small against the 5 minutes of NFR-3.

**Cost:** settling payments and refunds waits while emails are sent, longer with a slower mail server.

**Revisit when:** a real mail server is used, or payments wait more than a minute behind emails.

### D-36: Pay through a separate PHP-FPM pool

**Decision:** payment requests get their own PHP-FPM workers, so a slow provider can’t take those that serve event pages and holds. It was built on Jan 2, 2027, with 30 workers for payments and 20 for everything else. This settles the “revisit when” of D-7.

**Alternatives:** move the provider call to the worker, and have the browser poll for the result.

**Why:** with a provider that takes 2 seconds, 20 shared workers missed NFR-5 (D-7). The worker runs one call at a time, so 500 payments would need about 17 minutes, or dozens of workers.

**Cost:** 30 more processes and their database connections. In the slow-provider load test the peak was 54 or 55 connections of 100, against 42 before, and 39 with the session closed but no pool (D-37). If all 50 workers had their session open at once, they would need more than 100; no sample came near that. A sign-in uses a third connection, so with all workers busy the calculated worst case is 122, over the limit of 100. This isn’t measured: the load test signs everyone in beforehand. Payments can still queue behind each other.

**Measured on Jan 2, 2027:** with a provider that takes 2 seconds, three runs: p95 was about 4 ms for the event page and 12 to 13 ms for holds, and the longest payment 5.5 to 5.7 seconds, against the 10 of NFR-17. No connection was refused, and all 500 payments ended in a confirmed registration. In one run with a provider that never answers a charge in time, payment requests took up to 54 seconds and were answered “pending”. See `loadtest/results/2027-01-02-payment-pool.md`, and “Risks” in the design document.

**Revisit when:** the load test still misses NFR-5 with the pool, or payments queue for too long.

### D-37: Close the session before calling the provider

**Decision:** the payment request saves and closes the session before it starts the payment, and stops Symfony from writing it again with the response, by removing the request attribute `_security_firewall_run`. It also takes the session cookie that PHP queued out of the payment’s answer, and no other cookie, with `SessionUtils::popSessionCookie()`. A waiting payment then holds one database connection instead of two.

**Alternatives:** close the session and let Symfony reopen it for its write; or keep it open and raise `max_connections`.

**Why:** the session has a database connection of its own, and the 20 workers of the `www` pool and the 30 payment workers of D-36, with two each, would reach the limit of 100. Reopening isn’t safe: when tried on Jan 2, 2027, a runner who signed out in another tab while paying was signed back in by the payment’s response. Skipping the write loses nothing, because the user hasn’t changed and closing the session already extends its 2 hours.

The cookie is removed because PHP queues it when the session starts, and Symfony takes it out of an answer only while the session is still open. Left in, the late answer of a runner who signed out and in again in another tab would replace the new cookie with the old, dead one, and sign them out.

`PaymentSessionTest` checks the one connection, the 2 hours, the sign-out and the new sign-in. In one run of the slow-provider load test before the pool, on Jan 2, 2027, peak connections were 39 instead of 42, and the median 22 instead of 41. The peak came from the requests queued behind the payments, which used two each (`loadtest/results/2027-01-02-payment-pool.md`).

**Cost:** it relies on an attribute and a class, `SessionUtils`, that are both internal to Symfony. If an upgrade changes the attribute, the test of signing out while paying fails; if it changes the class, the payment tests in `PaymentSessionTest` fail.

**Revisit when:** Symfony changes how it writes the session, or `max_connections` can grow.

## Scope

### D-9: Require an account, with one active hold at a time

**Decision:** runners sign in before holding a spot, and each account can have one active hold.

**Alternatives:** guest checkout, which is quicker for the runner.

**Why:** it stops one person from holding many spots while others see “sold out”.

**Cost:** an extra step before registering, and someone could still create several accounts.

**Revisit when:** group checkout is added.

### D-10: Register one participant per checkout

**Decision:** each checkout registers one person, who can be the account holder or someone else. A parent checks out once per child. The same participant can’t be registered twice for one distance.

**Alternatives:** group checkout, estimated at 25–40% more work on the registration flow. It needs several holds at once, mixed distances and partial refunds.

**Why:** it covers families with little extra work, and it already separates the account from the participant.

**Cost:** a family pays several times and might not get every spot.

**Revisit when:** plan 2 is done. Group checkout comes next, as plan 2b.

### D-11: Always refund cancellations in full

**Decision:** when an organizer cancels a registration, the runner gets all their money back.

**Alternatives:** refund rules set by each organizer, such as 50% in the last month.

**Why:** only organizers can cancel in version 1, so a full refund is a fair default.

**Revisit when:** runners can cancel for themselves.

### D-12: Leave the waiting room for a later version

**Decision:** version 1 has no queue in front of checkout.

**Alternatives:** let runners into checkout in batches, estimated at 30–60% more work on the registration flow.

**Why:** nothing shows yet that it is needed. It would sit in front of the hold, not replace it, so it can be added later.

**Cost:** all the demand reaches the app at once.

**Revisit when:** load tests miss the latency or error target after simpler fixes.

## Adding a decision

Record a decision when changing it later would be expensive, or when someone could reasonably ask “why did you do it that way?” Add a row to the summary, then copy this template:

```
D-17: The decision, as a short instruction

Decision: what we will do.
Alternatives: what else we considered.
Why: the reason, with a test result if there is one.
Cost: what we give up.
Revisit when: the evidence that would change our mind.
```

When a decision changes, keep the old entry, set its status to Superseded and name the decision that replaces it. The history of what changed, and why, is the most useful part to talk about in an interview.
