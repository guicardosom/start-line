# Race registration platform: software design document

Dec 27, 2026 · @Gui

## Design at a glance

One Symfony application and one PostgreSQL database handle everything, and a background worker finishes what no user is waiting for. Three ideas keep registrations correct during a rush:

1. **A counter guards capacity.** One conditional update takes a spot or reports “sold out”.
2. **Payment calls happen outside database transactions.** The app records what it is about to do, calls the provider, then records the result.
3. **Unfinished work lives in the database.** A crash loses nothing, because the worker finds the work again.

IDs such as NFR-1 refer to the [requirements](https://claude.ai/artifact/3sGQsMUeRL7cHSkNRWX6Wn), and IDs such as D-6 to the [decision log](https://claude.ai/artifact/RN5JMuEVESZyZBxknCdysq).

## Architecture

The system is a modular monolith that runs as a web app and background workers (D-1, D-8). The web app answers requests, and the workers handle work that has no request behind it. One worker does the jobs that only need the database, and a second one makes the calls to the payment stand-in and the email catcher, so that a slow call can’t delay hold expiry (D-20).

*Diagram: The web app and the workers share one codebase and one database (architecture · three processes, one database, two stand-ins)*

One Symfony codebase\
Browser · React and TypeScript\
Web app · answers runners and organizers · Accounts, Events, Registration, · Payments, Notifications\
Background worker · expires holds, · checks the counter\
External worker · settles payments, · sends refunds and emails\
PostgreSQL · all data and to-dos\
Payment stand-in · can be slow or fail\
Email catcher · shows emails locally

PHP-FPM, which runs the web app, has two pools of worker processes, and each worker handles one request at a time. The `payments` pool has 30 for `/orders/{id}/payments`, with or without `/index.php` in front, and the `www` pool has 20 for everything else. nginx chooses the pool by the URL. A slow provider keeps payment workers waiting, not those that serve event pages and holds (D-36).

Everything runs in Docker containers on one computer and starts with one command (NFR-15). Version 1 has no cache or separate message queue; either is added only if a load test shows the need.

## Modules

Each module owns its tables. Other modules call its interface and never query its tables directly (NFR-14).

| Module | Owns | Offers to other modules |
| --- | --- | --- |
| Accounts | `accounts`, sessions | Who is signed in, and their role |
| Events | `events`, `distances` | Event details; take a spot; release a spot |
| Registration | `orders`, `holds`, `participants`, `registrations` | Start, finish, expire and cancel a registration |
| Payments | `payments`, `refunds` | Charge, close and refund |
| Notifications | `outbox_emails` | Queue an email; send the queued ones |

Registration coordinates the others. Because they share one database, it can finish a payment, confirm a spot and queue an email in a single transaction. Splitting these modules into services would turn that transaction into a multi-step process with undo steps.

## Data model

An order is separate from its hold and its registration, so group checkout can later add several of each to one order.

*Diagram: Every hold and registration draws on one spot count (data model · nine related tables)*

An arrow points from a record to the records that belong to it\
accounts · email, password hash, role\
events · name, date, time zone, · opens, closes, status, waiver\
distances · name, price, · capacity, spots\_taken\
orders · price at hold, status\
holds · account, expires at, status\
payments · amount, request key, status\
registrations · name, birth date, status\
refunds · amount, request key, status\
participants · name, birth date, · emergency contact, waiver accepted at

A tenth table, `outbox_emails`, stores emails waiting to be sent: recipient, subject, body, status, attempts and next attempt time. A participant belongs to an order, one per order for now, and the account is on the order. The waiver is the event’s text that the runner accepts (RUN-4). Two more tables belong to Symfony rather than the application: `sessions` (D-4) and `cache_items`, which holds the sign-in attempt counters (D-15). Prices are stored in cents and times in UTC.

### Rules the database enforces

These hold even if the application code has a bug.

| Rule | How | Protects |
| --- | --- | --- |
| Spots taken stay between 0 and capacity | Check constraint on `distances` | NFR-1 |
| One active hold per account | Unique index on `holds`, active rows only | SYS-2 |
| A hold belongs to the same account as its order | Foreign key from `holds` (order, account) to `orders` | SYS-2 |
| Order prices are not negative | Check constraint on `orders` | RUN-5 |
| One participant per order | Unique constraint on `participants` | D-10 |
| One registration per participant | Unique constraint on `registrations` | SYS-2 |
| One pending or confirmed registration per person (name and birth date) per distance | Unique index on distance, normalized name and birth date, those rows only (D-21) | SYS-2 |
| A registration’s name and birth date are its participant’s | Foreign key from `registrations` to `participants` | SYS-2 |
| A registration belongs to the same order as its participant | Foreign key from `registrations` (participant, order) to `participants` | SYS-2 |
| A request key is used once | Unique constraints on `payments` and `refunds` | NFR-2 |
| One pending or paid payment per order | Unique index on `payments`, those rows only | NFR-2 |
| One refund per payment | Unique index on `refunds` | NFR-3 |
| Payment and refund amounts are not negative | Check constraints on `payments` and `refunds` | RUN-5 |

### Statuses

| Record | Statuses |
| --- | --- |
| `events` | draft, published |
| `orders` | open, completed, expired, refunded, released |
| `holds` | active, used, expired, released |
| `registrations` | pending, confirmed, cancelled |
| `payments` | pending, paid, failed |
| `refunds` | pending, sent, refused |
| `outbox_emails` | pending, sent, refused |

## Registration flow

A registration takes three short transactions, with the slow payment call between the second and third.

1. **Hold a spot.** Create the order and the hold, then add 1 to `spots_taken`. If the counter doesn’t change, roll back and answer “sold out”. Before this, the runner’s own overdue hold is expired in a separate transaction: releasing one distance and taking another in the same transaction would lock two `distances` rows, which can deadlock.
2. **Start the payment.** Save the participant and when they accepted the waiver, and save a `pending` payment with its request key together with a `pending` registration. The unique index refuses a person who already has one for this distance, before anyone is charged (D-24). No payment starts after the hold’s 10 minutes.
3. **Call the provider.** Send the same request key, through the `PaymentProvider` interface, to the payment stand-in (D-23). No transaction is open and no rows are locked. The session was closed before step 2, so a request waiting here holds one database connection, not two (D-37).
4. **Finish.** Mark the payment `paid`, the hold `used` and the registration `confirmed`, and add the confirmation email to `outbox_emails`. If the payment fails, or is refunded because the race sold out, the `pending` registration is deleted instead.

The counter update that takes a spot:

```sql
UPDATE distances
SET spots_taken = spots_taken + 1
WHERE id = :id AND spots_taken < capacity;
-- 1 row changed: spot taken. 0 rows: sold out.
```

It runs last in step 1 because every runner competes for that row, so it should stay locked for as short a time as possible. A late payment is the exception: whether it gets a spot decides everything else, so it asks first.

**Releasing** (RUN-9, D-16) is one transaction: mark the hold `released` if it is the runner’s own, still `active` and not overdue, mark the order `released`, then subtract 1 from `spots_taken`. An overdue hold counts as expired even if the worker hasn’t reached it: the release is refused and the hold is expired there and then. A hold with a pending payment can’t be released, because the charge may still succeed. This is checked after the hold’s `UPDATE`, in the same transaction: the `UPDATE` waits for a payment that is being started, so the check then sees it.

**A payment that started in time can finish** (D-25). If the payment is still `pending` when the 10 minutes run out, the hold is kept until the payment is settled, for 2 minutes at most. The expiry checks this after its own `UPDATE`, as a release does. `expires_at` doesn’t change, and no new payment can start after it.

**Releasing and expiring can’t both win** either, for the same reason as below.

**Finishing and expiring can’t both win.** Each updates the hold only where its status is still `active`, so the second one changes nothing. Finishing locks the hold before anything else, so it knows which of the two happened. If expiry won, the late payment rule applies: take a new spot if one is left, otherwise refund in full (SYS-4).

**Cancelling** is one transaction: mark the registration `cancelled`, create a `pending` refund, queue the email and subtract 1 from `spots_taken`. The worker then sends the refund.

## Background worker

A worker is the same Symfony code started with a different command, in its own container. It looks for work in the database, so it can stop and restart at any time. There are two (D-20): `app:worker` expires holds and checks the counter, and `app:worker:external` settles payments, sends refunds and sends emails. The intervals are starting values.

| Job | Runs every | What it does |
| --- | --- | --- |
| Expire holds | 10 seconds | Marks overdue holds `expired` and subtracts 1 from `spots_taken` for each; a hold with a `pending` payment gets up to 2 more minutes (D-25) |
| Settle payments | 30 seconds | Closes the request key of payments `pending` for over 30 seconds, then finishes or fails them (D-19) |
| Send refunds | 30 seconds | Sends `pending` refunds, each with its own request key, and marks them `sent`, or `refused` if the provider won’t make them |
| Send emails | 5 seconds | Sends unsent `outbox_emails` rows, and retries a failure after 15 seconds, then 30, 60, 120, 240, and every 5 minutes from then on. Marks an email `refused` if the mail server says the recipient’s mailbox is gone (D-27) |
| Check the counter | 1 minute | Compares `spots_taken` with active holds plus confirmed registrations, and logs any difference |
| Report waiting work | 1 minute | Logs the number and oldest age of pending payments, pending refunds, refused refunds, unsent emails and refused emails (NFR-12). `app:worker` does this, so the numbers keep coming if the other worker is down |

Every job is safe to repeat, except that an email can be sent twice, for example after a crash at the wrong moment. That is better than never sending it.

Both workers run their jobs one after another, in the same loop (`JobLoop`).

- A round expires every hold that was overdue when it started, except the ones kept for a pending payment, oldest first, each in its own transaction. It reads them 500 at a time, carrying on after the last one read, so one that fails is logged, tried again next round, and never holds back the others. Holds that fall due during the round wait for the next one, so a round always ends. A large backlog delays the counter check until it is cleared.
- If a connection is lost while a hold is being expired, that hold is logged and the round carries on if the database can be reached again. If it can't, the round ends there, logging that hold and the failed job, not every hold left.
- Settling payments and sending refunds work the same way. The worker claims the one that has been due the longest by moving its next try 30 seconds ahead, commits that, and only then calls the provider. So no transaction is open during the call, two workers never take the same one, and if a worker dies, its item is simply due again. A round only claims items that were due when it started. So it tries each one once at most, and always ends, however slow the provider is.
- After 3 calls in a row without an answer, the round ends: the provider is probably down, and every other item would also wait for up to 5 seconds. Any answer starts the count again, so a few bad items don't end a round, and when one does end, the items it didn't reach come first in the next. Any other error is logged, and the round carries on with the next item.
- A refund is marked `sent` only after the provider has answered. After a crash in between, it is sent again with the same request key, and the provider doesn't refund twice.
- A refund that the provider refuses, because it knows no such charge (404) or has already refunded it with another key (409), is an answer about that refund only, so the round carries on. Asking again would get the same answer, so the refund becomes `refused`, is logged as an error once, and isn't tried again. Someone has to look into it. Until then it stays in the line about waiting work, and `app:payments:check` reports it. The logged error names the HTTP status, and what to do by hand depends on it:
  - **404, no such charge:** the money has not gone back. Fix the cause, then set the refund back to `pending`, and the next round sends it with the same request key: `UPDATE refunds SET status = 'pending' WHERE id = <id> AND status = 'refused';`
  - **409, already refunded with another key:** the provider will refuse our key for ever, so don't set it back to `pending`. Confirm at the provider that the full amount went back, then record that: `UPDATE refunds SET status = 'sent', sent_at = <when it went back> WHERE id = <id> AND status = 'refused';`. If it didn't all go back, leave the refund `refused` until that is sorted out with the provider.
- Sending emails claims work in the same way, except that the wait grows with each attempt. It differs in when a round ends:
  - **The mail server can't be reached**, closes the connection or doesn't answer: the round ends at once, and the next one, 5 seconds later, starts with the emails this one didn't reach. This never makes an email `refused`, however old it is. An email that makes the server hang up looks the same, so it can cost the others a round now and then, but never blocks them.
  - **The server refuses one email**, whatever the reason: that says nothing about the others, so the round carries on.
- The worker connects before it claims an email. So an outage costs no email an attempt, and a server that turns every connection away, even with a permanent code such as 554, marks nothing `refused`. It connects only if an email is due. During an outage it tries again every 5 seconds, and the growing waits apply only to emails that were really tried.
- What a refusal does depends on what the server refuses, and on the enhanced status code in its reply (D-27), such as the `5.1.1` in `550 5.1.1 No such user`. Only a refusal of the recipient, in answer to `RCPT TO`, can make an email `refused`:
  - **The recipient's mailbox is gone** (5.1.1, 5.1.2, 5.1.3, 5.1.6, 5.1.10, 5.2.1, 5.2.2): the email becomes `refused` at once.
  - **The mailbox is unavailable for now** (4.1.1, 4.2.1, 4.2.2): it stays `pending` and is retried at the usual waits. If it was saved more than 24 hours ago, it becomes `refused`.
  - **Any other code, or none**, even after a 550: it stays `pending` and is retried, however old it is. So does an email whose sender or content is refused, whatever the code: a 5.1.1 in answer to `MAIL FROM` is about our own address. This is mostly a fault on our side, such as a sender address the server doesn't accept (5.1.8) or a server that won't send for us (5.7.1). Once that is fixed, the emails go out by themselves. Each such refusal is logged as a warning, with the server's codes.
- An address that Symfony's mailer itself rejects, such as `a..b@example.com`, never reaches the server. The email stays `pending`, and each attempt logs an error with its ID. Signup refuses such an address, but an account created before it did can have one. To fix it, correct `recipient`; the next attempt then sends it.
- A `refused` email is logged as an error once, with its ID and the server's codes, and isn't tried again. It stays in the line about waiting work until someone deals with it. Exceptions from the mailer can quote the address, so only their class and those codes are logged (NFR-11). Fix the cause, then set the email back to `pending`:

  ```sql
  UPDATE outbox_emails
  SET status = 'pending',
      attempts = 0,
      next_attempt_at = now()
  WHERE id = :id
      AND status = 'refused';
  ```

  An email older than 24 hours gets one more try this way: if the mailbox is still gone or unavailable, it becomes `refused` again.
- An email is marked `sent` only after the server has taken it. So it is sent twice (D-8) if, after the server took it, the worker crashes, the server's confirmation never arrives, or marking it `sent` fails.
- The worker closes its connection to the mail server after each round, because one that died between rounds would cost the next email an attempt.
- The check reads both numbers in one repeatable-read transaction, so holds taken during a rush don't look like differences. `app:counter:check` runs it by hand and exits with 1 if there is a difference.
- `app:payments:check` is run by hand, in the same kind of transaction. It exits with 1 if a `paid` payment has neither a confirmed registration nor a refund, or if a `pending` payment and a `pending` registration don't come together, or if a refund is `refused`.
- A job that fails is logged and runs again at its next turn. The database connection is closed after each job, so a database restart between rounds costs no failed job. A connection lost while the expiry job reads its holds, or during the counter check, fails that job, as does a database that stays unreachable; the next job connects afresh.
- On SIGTERM a worker finishes the hold, payment, refund, email or job it is on and exits. The PHP image's default stop signal is SIGQUIT, so `compose.yaml` sets SIGTERM for both workers. The external one gets 30 seconds to stop, because an email to a server that stops answering can take 20.
- Unlike the web app, the workers see code changes only when restarted; `make up` restarts them.

## Failure handling

The hardest failure is a crash after the provider charges the card but before the app records it. The payment is still `pending` in the database, so the worker asks the provider to **close** its request key (D-19). A provider that has a result answers with it. Otherwise it refuses that key from then on, so the original request can’t charge anyone later. The provider never calls the app: there are no webhooks (D-22).

| Provider’s answer | What the system does |
| --- | --- |
| Charged, hold still active | Finishes the registration |
| Charged, hold expired | Takes a new spot if one is left, otherwise refunds in full and deletes the `pending` registration |
| Declined | Marks the payment `failed` and deletes the `pending` registration; the runner can retry within the hold’s 10 minutes |
| Closed without a charge | The same as declined |
| No answer | Leaves the payment `pending` and asks again 30 seconds later or more; no answer is never treated as a failure |

Until the answer arrives, the runner sees “We’re confirming your payment”, never “payment failed”. Only the worker checks: opening the order page calls no provider, because a page that polls would tie up PHP workers on outside calls. A lost answer usually takes 30 to 60 seconds to settle.

| Other failure | What the system does |
| --- | --- |
| Database restarts | Each PHP worker fails one request with 500, then reconnects (D-18). A payment request that the provider has already answered gets 202 instead |
| The provider’s answer can’t be saved | Logs an error with the payment’s ID and answers 202. The payment stays `pending`, so it is settled like one without an answer |
| The provider refuses a refund | Marks it `refused` and logs an error. The worker doesn’t try it again. Someone settles it by hand: after a 404, fix the cause and set it back to `pending`; after a 409, confirm that the money went back and set it to `sent` (see “Background worker”) |
| Runner clicks Pay twice | The second request returns the first payment |
| Runner closes the tab | The hold expires and the spot returns |
| Email service is down | Emails wait in `outbox_emails`; registrations continue. Emails that weren't tried yet go out within seconds of the service coming back, and one whose sending was cut off within about 5 minutes (D-29) |
| The mail server refuses an email | If the server refuses the recipient because their mailbox is gone, marks it `refused` and logs an error. If the mailbox is unavailable for now, retries, and does the same once the email is over 24 hours old. A `refused` email isn’t tried again until someone sets it back to `pending`. After any other refusal, it stays `pending` and is retried (see “Background worker”) |
| A worker is down | Registrations continue. Without `app:worker`, overdue holds keep their spots; without `app:worker:external`, unanswered payments, refunds and emails wait |
| Same participant is paid for twice at once from two accounts | One payment starts; the other is refused before it is charged (D-24) |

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

`POST /accounts` returns 201, or 409 `email_taken`; emails are compared ignoring case, one that the mailer couldn’t send to is invalid, and passwords need at least 12 characters. `POST /sessions` returns 204, or 401 `invalid_credentials`, which doesn’t say whether the email or the password was wrong, or 429 `too_many_attempts` once a limit in NFR-16 is reached (then even the right password is refused until the minute is over).

Some endpoints need careful answers:

- **`POST /holds`** takes `{"distanceId": 1}` and returns 201 with the new hold (`holdId`, `orderId`, `distanceId`, `priceCents`, `expiresAt`), 200 with the same body when repeated, or 409 with a reason: `sold_out`, `registration_closed` or `hold_exists`. An unknown or draft distance is 404 `not_found`.
- **`GET /orders/{id}`** returns `id`, `status`, `priceCents`, `hold` (`holdId`, `distanceId`, `status`, `expiresAt`), `payment` (`status` of the latest payment, or null), `refund` (`status`: `pending`, `sent` or `refused`, or null) and `registrationId` (null until the registration is confirmed). A refunded payment stays `paid`, so look at `refund` too. Everything is read in one repeatable-read transaction, so a payment that finishes meanwhile isn’t shown half done. Another runner’s order is 404 `not_found`.
- **`DELETE /holds/{id}`** returns 204 once the spot is back. A hold that doesn’t exist, or is another runner’s, is 404 `not_found`. The runner’s own hold that is already released, expired (or overdue) or used is 409 `hold_not_active`, so a second release gets 409. One with a pending payment is 409 `payment_pending`, also while it is kept after its 10 minutes (D-25).
- **`POST /orders/{id}/payments`** takes the participant, the accepted waiver and a payment token, with an `Idempotency-Key` header of 16 to 64 letters, digits or hyphens. The answers are in the table below.
- **`GET /registrations`** returns the runner’s own registrations, newest first, including `pending` ones: `id`, `orderId`, `status`, `participantName`, `eventName`, `distanceName` and `eventDate`.

The body of `POST /orders/{id}/payments`:

```json
{
  "participant": {
    "name": "Ana Lima", "birthDate": "1990-05-17",
    "emergencyContact": { "name": "Rui Lima", "phone": "555-0100" }
  },
  "waiverAccepted": true,
  "paymentToken": "tok_ok"
}
```

| Case | Answer |
| --- | --- |
| Registered, now or by an earlier request | 200 `{"status": "confirmed", "registrationId": 1}` |
| Result not known yet, or it couldn’t be saved | 202 `{"status": "pending"}` |
| Declined, or a repeat of a key whose payment failed | 402 `payment_failed` |
| Charged after the hold ended, and no spot was left | 409 `refunded` |
| The hold has ended, and the order has no pending or paid payment | 409 `hold_not_active` |
| The participant already has a confirmed registration for this distance | 409 `already_registered` |
| Someone else is paying for the same participant and distance (D-24) | 409 `registration_in_progress` |
| The key belongs to another order’s payment | 409 `key_reused` |
| Missing or invalid header or body | 422 `invalid_request` |
| The order doesn’t exist, or is another runner’s | 404 `not_found` |
| nginx got no answer from PHP, which failed or took over 60 seconds | 502 or 504 `payment_result_unknown` |

nginx sends the 502 and the 504 itself, so the runner **may have been charged**, or may still be: after a 504 the request waits in PHP-FPM’s queue and is processed later. Retry with the same `Idempotency-Key`: that never charges twice, and returns the real result once there is one.

The hold’s 10 minutes are checked when PHP starts the payment, not when the runner clicks. A payment that queues past the end of its hold gets `hold_not_active`, and isn’t charged. PHP also checks the sign-in when it takes the payment from the queue: if the runner signed out before that, the payment gets 401 and isn’t charged.

A key that was used before gets the answer of its own payment. A new key on an order with a pending or paid payment gets that payment’s answer, even after the hold has ended. Neither calls the provider again. Only after a failed payment does a new key start another one.

`POST /holds` checks in this order, and the first match answers:

1. The distance doesn’t exist or is a draft: `not_found`.
2. The account’s overdue hold, if any, is expired now, in its own transaction, without waiting for the worker. The exception is a hold kept for its pending payment, for up to 2 minutes (D-25).
3. The account holds **this** distance, and the hold isn’t overdue: the existing hold (200), **even if registration has closed**. A retry gets the same answer as the request it repeats (SYS-5).
4. Outside `opens_at <= now < closes_at`: `registration_closed`.
5. The account holds **another** distance, or has an overdue hold that is kept (step 2), even for this distance: `hold_exists`. The hold is not moved or changed, and no spot is taken on the other distance. A hold that runs out in the few milliseconds after step 2 gets this answer too, and the next try expires it.
6. No spot left: `sold_out`.

So for another distance, `registration_closed` wins over `hold_exists`, and `hold_exists` wins over `sold_out`. If two requests from one account race, the unique index rejects the second one’s hold; it rolls back and answers as in steps 3 to 5. If the hold that blocked it is already gone, it tries once more, and answers `hold_exists` if that happens twice.

## Security

- Sign-in uses a session cookie that scripts can’t read, with sessions stored in PostgreSQL so several copies of the app can share them.
- A session ends after 2 hours without a signed-in request. Each request that reads the signed-in user starts the 2 hours again; requests that don’t (such as the health check) leave it alone. There is no limit on total age. An expired session is rejected at once, though its row is only deleted later, by PHP’s occasional clean-up. Signing in gives the session a new ID, and changing the password signs the account out.
- Web requests reuse their PHP worker’s database connection (D-18). Nothing may leave a `SET` setting or an advisory lock on it, because the next request would inherit it.
- The session has a database connection of its own. The payment request saves and closes the session before it starts the payment, and Symfony doesn’t write it again with the response, so a runner who signs out while paying stays signed out. Its answer carries no session cookie, so it can’t replace the cookie of a newer sign-in (D-37).
- Sign-in attempts are limited with Symfony’s `login_throttling` (NFR-16, D-15). Each attempt is counted before the password is checked and, if it succeeds, given back; success also clears the count for that email and address. So sign-ins still in progress count: more than 5 at once for one account, or more than 25 minus the attempts already counted for one address, are refused. Attempts refused by the email limit also count against the address. The windows are a fixed minute, so up to twice a limit can pass around an edge. A lock per counter keeps parallel attempts from overwriting each other; it is taken on a connection of its own, which closes with the request. The counters are keyed by a hash made with `APP_SECRET`, so no email or address is stored.
- Every organizer query filters by the signed-in organizer, and every order query by the signed-in runner (NFR-10).
- The payment stand-in, a small program of our own in its own container with its own SQLite data (D-23), uses made-up test tokens, so no card number ever reaches the app (NFR-11).

## Observability

Each request gets an ID that appears in every log line it causes, as `extra.request_id`. It is saved with the payment and with each email, so the external worker’s lines about a payment, its refund or an email have it too. Jobs with no request behind them, such as hold expiry, log no ID. The first metrics to collect are the ones that show where a rush gets stuck:

- Request latency and errors by endpoint
- Holds taken, expired and refused
- Payments by result, and the age of the oldest `pending` one
- Time spent waiting for database locks, and open connections
- Busy PHP workers, unsent and refused emails, and pending and refused refunds

## Load testing

k6 simulates the rush on the same computer: 5,000 signed-in runners compete for 500 spots within 60 seconds. `make loadtest` runs it, and the results are in `loadtest/results/`. With `PAY=1`, the runners who get a spot also pay for it (AT-1). `make crashtest` kills the app and both workers during such a rush, and checks that every payment is still settled (AT-5).

- It runs in its own environment, `loadtest` (`compose.loadtest.yaml`): like production (debug off, compiled cache), with the database `app_loadtest` and the cheapest password hashing. It gives the `www` pool 60 workers and PostgreSQL `max_connections=200`, where the normal stack has 20 and 100 (`WORKERS` and `MAX_CONNECTIONS` override this), and puts the normal stack back afterwards. The `payments` pool has 30 workers in both.
- Each run has a payment stand-in and an email catcher of its own, which start empty, like the database. So no refund can be refused because the stand-in has forgotten its charge, and the development ones keep their data.
- `app:loadtest:prepare` empties that database, creates one event and the runners, and signs them in beforehand, because hashing thousands of passwords would hide the behaviour being measured. It refuses to run in any other environment.
- It signs in 20 at a time. More than 25 in progress from one address, fewer if some have just failed, would be refused (NFR-16); the limits stay at their defaults.

1. Run the rush against the first version and record latency, errors and lock waits.
2. Check the counter against the real rows after every run (NFR-1), and the payments against the registrations (NFR-3).
3. Fix the largest bottleneck, one change at a time, and run it again.
4. Repeat with one row per spot instead of the counter, and compare (D-6).
5. Record each result in the decision log when it confirms or changes a decision.

## Risks

| Risk | Sign to watch for | Likely response |
| --- | --- | --- |
| Runners queue for the counter row | Lock waits grow during the rush | One row per spot, or a waiting room |
| A slow provider makes payments queue for their 30 PHP workers. They no longer take the workers of event pages and holds (D-36). Measured on Jan 2, 2027, with a 2-second provider: longest payment 5.5 to 5.7 seconds. A provider slower than the app waits is worse (see below) | Payment requests take over 10 seconds, or payments stay `pending` | For unsettled payments, run several copies of `app:worker:external` (`follow-ups.md`). For long queues, revisit D-36 |
| Too many database connections; each of the 50 PHP workers keeps one open even when idle (D-18). The peak in the load test was 55 of 100, but it had no sign-ins, because the runners are signed in beforehand. A sign-in uses a third connection. Calculated, not measured: with every worker busy at once, 20 × 3 + 30 × 2 + 2 background workers = 122, more than 100. At the limit, a request that needs a new connection fails with 500, and nobody is wrongly charged | Connection errors | Limit PHP workers or add a connection pooler. Not in transaction mode (such as PgBouncer’s) while the sign-in limiter uses `pg_advisory_lock`: the lock belongs to the database session, so it can be left held and hang sign-ins (D-15) |
| The counter drifts from the real rows | The counter check logs a difference | Fix the cause, then correct the counter |
| The event page is read far more than it changes | Browse requests dominate database time | Cache it for a few seconds; the counter still decides who gets a spot |
| Response time hints whether an email has an account: an unknown email is answered faster than a wrong password | Timing many sign-ins separates the two | Check a dummy password hash when the email is unknown. Handle later |
| Signup reveals whether an email has an account (409 `email_taken`), and `POST /accounts` has no rate limit while hashing a password on every request (about 0.28 s of CPU), so an anonymous client could use up the CPU and the PHP workers | Many signup requests; CPU and PHP workers busy | Limit it before any public demo |
| Names with invisible characters, such as a zero-width space, pass the duplicate check | Two registrations that look the same | Remove format characters before comparing |
| The external worker runs one job at a time, so slow emails delay settling payments and refunds. Measured on Jan 1, 2027: a round of 500 emails takes 22 seconds, even with the email catcher on the same computer | The waiting work grows while the mail server is slow | Limit how long a round may take, or give email its own process. Neither for now (D-35) |

### A provider slower than 5 seconds

The app stops waiting after 5 seconds.

**Payments queue.** 30 workers then finish 6 payments a second. In the load test's rush, the simulated longest wait is about 55 seconds, just inside nginx's 60, so a few runners could get a 504. In one run on Jan 2, 2027, payment requests took up to 54 seconds, with no 504. If everyone pays at once, the simulation gives about 79 seconds, and about 140 of 500 get the 504.

**Unanswered payments wait for the worker.** They stay `pending`, although most were charged. One external worker settles them, one call at a time, and a round ends after 3 unanswered calls in a row (D-28). This table is a **simulation** of 500 pending payments:

| The provider, when asked to close a payment | Settled | Past the end of their hold |
| --- | --- | --- |
| Answers at once | All, within about 2 minutes | 0 |
| Takes 2 seconds | All, after about 18 minutes | About 180 |
| Takes just under 5 seconds | All, after about 42 minutes | About 365 |
| Gives no answer half of the time | All, after almost 2 hours | About 450 |
| Never answers in time | None. Each round stops after 3 calls, until the provider recovers | All 500 |

Only the first case has been measured, in the run above: every payment was settled, the longest 61 seconds after it started. NFR-3 allows 5 minutes, so only that case meets it.

**What runners see.** A hold with a pending payment ends 12 minutes after it began at the latest: its 10 minutes and 2 more (D-25). Then its spot can be sold to someone else. When the payment is settled at last, a runner who was charged is registered if a spot is left, and **refunded if it was resold** (SYS-4). Until then they see “We’re confirming your payment”. While the provider doesn't answer, refunds wait too. The pool doesn't cause this and doesn't solve it.

## Diagrams in text form

**Processes:** browser -> web app -> PostgreSQL. Both workers use the same codebase and database. The web app and `app:worker:external` call the payment stand-in; `app:worker:external` sends to the email catcher.

**Table relationships (one to many):** account -> event -> distance; account -> orders; orders -> hold, participant, registration, payment; payment -> refund; distance -> hold, registration; participant -> registration.

**Registration states:** held -> confirmed (payment succeeds) -> cancelled (organizer cancels, full refund). Held -> expired (time runs out). Held -> released (runner releases it). A late successful payment is confirmed if a spot is left, otherwise refunded. A failed payment can be retried within the hold’s 10 minutes. The registration row is `pending` from the start of a payment until it is confirmed, or deleted if the payment fails or is refunded (D-24).
