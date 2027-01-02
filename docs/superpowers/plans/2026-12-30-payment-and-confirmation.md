# Payment and Confirmation Implementation Plan (plan 2 of 4)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A runner with a hold can pay and be registered, and every successful payment ends in a registration or a full refund, even when the app or the payment provider fails part way.

**Architecture:** Paying is a short transaction that saves a `pending` payment, a provider call with no transaction open, and a second short transaction that records the result. Whatever is left unfinished stays in the database, where a second worker process finds it. That process makes the slow outside calls: unsettled payments, refunds and emails.

**Tech Stack:** As in plan 1, plus Symfony Mailer 7.4, Mailpit (catches emails locally) and a small payment stand-in in PHP with SQLite.

**Spec:** `docs/requirements.md`, `docs/design.md`, `docs/decisions.md`. Written against `main` at `e666b9f`.

**Requirements covered:** RUN-4 to RUN-8, SYS-4, NFR-2, NFR-3, NFR-8, NFR-9, AT-1 to AT-6. Organizer cancellation (ORG-6) is plan 3.

## Decisions this plan adds

Task 1 records these in `docs/`. Gui agrees to them before Task 1 starts.

**D-19: Close an unanswered payment instead of sending it again.** When a payment has no known result, the worker asks the provider to *close* its request key. The provider answers `charged` or `declined` if it has a result. Otherwise it refuses that key from then on, and the payment is marked `failed`. No answer is never treated as a failure: a payment is `failed` only when the provider declined it or closed it uncharged, and stays `pending` until then.
- Alternatives: look the key up and resend it if unknown, as `docs/design.md` says now; or mark the payment failed after a timeout, which could charge a runner twice when they retry.
- Why: after a lookup says "unknown", the original request could still arrive and charge someone whose payment we marked failed. Closing removes that gap. It also means the payment token is never stored.
- Cost: relies on the provider supporting it, and a runner whose request was lost has to press Pay again.
- Revisit when: using a real provider, whose own cancel or webhook rules would replace this.

**D-20: Make outside calls in their own worker process.** `app:worker` keeps the database-only jobs. `app:worker:external` settles payments, sends refunds and sends emails.
- Alternatives: one worker with time limits on each job.
- Why: a provider that times out blocks a worker for 5 seconds per call. In one process that delays hold expiry, which has 30 seconds (NFR-7).
- Cost: one more container.
- Revisit when: the two never compete in practice.

**D-21: Copy the participant's name and birth date into `registrations`.** A unique index on distance, normalized name and birth date, for `pending` and `confirmed` registrations, stops the same person being registered twice for a distance (SYS-2). A foreign key to `participants` keeps the copies equal.
- Alternatives: check only in PHP, which two checkouts at the same moment can both pass; or lock the distance while checking, which makes every runner wait on its row.
- Why: a PostgreSQL index covers one table, and the distance and the identity are in different ones.
- Cost: repeated personal data, and correcting a registered person's name or birth date means changing both tables together.
- Revisit when: organizers can correct participant details (plan 3), or participants get a lasting identity of their own.

**D-22: Ask the provider for results, without webhooks.** The worker settles payments that got no answer. The provider doesn't call us.
- Alternatives: webhooks as well as the worker. They can't replace it, because a webhook can arrive late, twice or never.
- Why: most payments are answered during the request, and the worker alone settles the rest within the 5 minutes of NFR-3.
- Cost: a lost answer usually takes 30 to 60 seconds to settle, instead of a second or two.
- Revisit when: using a real provider, or payment methods that take minutes or days. A webhook would call `RegistrationFinisher::finish`, which is safe to repeat, after checking the signature.

**D-23: Use our own payment stand-in, behind an interface.** Payments go to a small program we write, in its own container with its own SQLite data. The app reaches it over HTTP through `PaymentProvider`, which has three methods: `charge`, `close` and `refund`. This adds detail to D-3.
- Alternatives: a real provider's test mode, such as Stripe's; or a fake class inside the app.
- Why: slow, lost and declined answers can be caused on demand, load tests can send as many payments as they need, and everything runs offline at no cost. A separate process keeps its charges when the app is killed, which a class inside the app can't.
- Cost: it behaves the way we wrote it, so it can't show how a real provider differs, and it is code to maintain.
- Revisit when: a public demo or real payments are wanted. A real provider needs a new `PaymentProvider`, its own way to do what `close` does (D-19), and probably webhooks (D-22).

**D-24: Reserve the participant when payment starts.** The transaction that saves the `pending` payment also saves a `pending` registration. The unique index of D-21 covers it, so a second checkout for the same person and distance is refused before it is charged. Payment success makes the registration `confirmed`. If the payment fails, or is refunded because the race sold out, the pending row is deleted and the person can be registered again.
- Alternatives: create the registration only when the payment succeeds, and refund whoever pays second.
- Why: refusing someone is better than charging and refunding them, and finishing a payment no longer has to handle duplicates.
- Cost: if a payment's answer is lost, nobody can register that person in that distance until it is settled, usually 30 to 60 seconds, or longer while the provider is down. The row is deleted instead of marked `failed` so a retry can correct the name; the failed attempt stays in `payments`.
- Revisit when: runners are often refused because of a payment that is still being settled.

**D-25: Let a payment that started in time finish.** A runner has 10 minutes to press Pay. If a payment is still `pending` when they run out, the hold is kept until the payment is settled, for 2 minutes at most. No new payment can start after the 10 minutes, so this time is for finishing and not for trying again. This changes part of D-5, which ended the hold at 10 minutes whatever the payment was doing.
- Alternatives: no extra time, as in D-5; extend the hold for everyone who presses Pay, which also gives time for another attempt; or keep the hold until the payment is settled, with no limit.
- Why: someone who paid in the last seconds could be charged and then refunded because their spot had gone. Settling an unanswered payment usually takes 30 to 60 seconds, so 2 minutes covers it with a margin. The limit keeps a provider outage from locking spots.
- Cost: a spot can be blocked for up to 12 minutes. A runner whose last payment fails after the 10 minutes loses the spot. The late payment rule (SYS-4) is still needed when settling takes longer.
- Revisit when: settling often takes longer than 2 minutes.

**Changes to `docs/design.md`**

| Now | Becomes | Why |
|---|---|---|
| Opening the order page triggers a payment check | Only the worker checks | A page that polls would tie up PHP workers on outside calls |
| `participants` belongs to an account | Belongs to an order, and holds `waiver_accepted_at` | The account is already on the order; group checkout can later allow several per order |
| Unique index on participant and distance | `registrations` copies the normalized name and birth date, tied to `participants` by a foreign key | See D-21 |
| A hold ends at 10 minutes even if a payment is pending | Kept until the payment is settled, 2 minutes at most | See D-25 |
| `outbox` | `outbox_emails` | Table names are plural |
| The registration is created when the payment succeeds | Created as `pending` when the payment starts, a new registration status | See D-24 |
| The same participant paid for twice at once: one is refunded | The second is refused before paying | See D-24 |
| No waiver text | `events.waiver` | RUN-4 needs something to accept |

## Global Constraints

- All rules in `CLAUDE.md` apply, including SQL naming and `docs/code-comments.md`.
- No provider or email call while a database transaction is open. Provider calls take at most 5 seconds in total, SMTP at most 10.
- **Lock order in every transaction:** the order's hold first, so that everything about one order takes turns, and `distances` last. The one exception is a late payment, which must know whether it got a spot before it writes the rest (Task 4).
- A `pending` registration exists exactly while its order has a `pending` payment. Both change in the same transaction.
- Nothing about a payment changes unless its status is still `pending`; the `UPDATE` checks it.
- `expires_at` is always 10 minutes after the hold started, and is never changed. No payment starts after it. The 2 extra minutes of D-25 are applied only when deciding whether to expire the hold.
- A payment is for exactly the order's `price_cents`. The amount never comes from the request.
- Request keys, payment tokens, names, birth dates, phone numbers and emails never appear in logs. Log IDs.
- New modules are `App\Payments` (`payments`, `refunds`) and `App\Notifications` (`outbox_emails`). Neither depends on `App\Registration`.
- Only tests use `FakePaymentProvider`. The running app always talks to the stand-in over HTTP.
- The repo keeps each module in one flat folder. If files have been regrouped by role since this was written, follow the new layout.

## Review Focus

Each line has a test in the task named.

1. The provider charges the runner but the answer is lost: they are never told "failed", and end up registered (Tasks 5, 6).
2. A runner corrects a typo in the name and retries after a declined card: the new name is registered (Task 3).
3. Two parents pay for the same child in the same distance at the same moment: one payment starts, and the other parent is refused without being charged (Task 3).
4. Names that differ only in case, spacing or how an accent is encoded count as the same person (Task 3).
5. One payment or email that always fails doesn't hold up the ones behind it (Task 6).

## File Structure

```
stand-ins/payments/index.php          the payment provider, outside backend/ on purpose
backend/src/Payments/                 PaymentProvider, HttpPaymentProvider, ProviderResult, ProviderUnavailable,
                                      Payment, PaymentStatus, PaymentStore, RefundService
backend/src/Notifications/            Outbox, OutboxSender
backend/src/Registration/             ParticipantDetails, CheckoutService, CheckoutOutcome, CheckoutResult,
                                      RegistrationFinisher, PaymentSettler, PaymentController,
                                      RegistrationReader, RegistrationController, PaymentCheckCommand,
                                      PayOrderCommand, PayResult, PayOutcome, FinishOutcome,
                                      ExternalWorkerCommand
backend/src/Shared/JobLoop.php        the loop now inside WorkerCommand, shared by both workers
backend/tests/Support/FakePaymentProvider.php
loadtest/crash-test.sh
```

---

### Task 1: Schema and decisions

**Files:**
- Create: one migration, dated after `Version20261229030000`
- Modify: `CLAUDE.md`, `docs/design.md`, `docs/decisions.md`, `docs/requirements.md`, `backend/src/Events/EventCatalog.php`, `EventDetails.php`, `backend/tests/Support/Fixtures.php`, `backend/tests/Shared/SchemaNamingTest.php` (its table list)
- Test: `backend/tests/Registration/SchemaRulesTest.php`, `backend/tests/Events/EventApiTest.php`

**Interfaces:**
- Produces: the tables below. `GET /events/{id}` gains `waiver`.
- Produces: `Fixtures::order(int $accountId, int $priceCents = 5000): int`, `Fixtures::participant(int $orderId, string $name = 'Ana Lima', string $birthDate = '1990-05-17'): int`

| Table | Columns, besides `id` |
|---|---|
| `events` | add `waiver` text, not null, default `'I take part at my own risk.'` |
| `participants` | `order_id` (unique), `name`, `normalized_name`, `birth_date`, `emergency_contact_name`, `emergency_contact_phone`, `waiver_accepted_at` |
| `registrations` | `order_id`, `participant_id` (unique), `distance_id`, `normalized_name`, `birth_date`, `status` (pending, confirmed, cancelled), `created_at`, `confirmed_at` (nullable) |
| `payments` | `order_id`, `request_key` (unique), `amount_cents` (>= 0), `status` (pending, paid, failed), `request_id` (nullable), `created_at`, `next_check_at`, `finished_at` (nullable) |
| `refunds` | `payment_id` (unique), `request_key` (unique), `amount_cents` (>= 0), `status` (pending, sent), `created_at`, `next_attempt_at`, `sent_at` (nullable) |
| `outbox_emails` | `recipient`, `subject`, `body`, `status` (pending, sent), `attempts` (default 0), `request_id` (nullable), `created_at`, `next_attempt_at`, `sent_at` (nullable) |

Three constraints carry the important rules:

```sql
-- registrations: the copied identity can't differ from the participant's.
-- Needs uq_participants_identity UNIQUE (id, normalized_name, birth_date).
CONSTRAINT fk_registrations_participant_identity
    FOREIGN KEY (participant_id, normalized_name, birth_date)
    REFERENCES participants (id, normalized_name, birth_date)

CREATE UNIQUE INDEX uq_registrations_distance_id_participant
    ON registrations (distance_id, normalized_name, birth_date)
    WHERE status IN ('pending', 'confirmed');

CREATE UNIQUE INDEX uq_payments_order_id
    ON payments (order_id)
    WHERE status IN ('pending', 'paid');
```

Also add partial indexes on `payments (next_check_at)`, `refunds (next_attempt_at)` and `outbox_emails (next_attempt_at)`, each `WHERE status = 'pending'`, and an index on `registrations (order_id)`.

- [ ] **Step 1: Write the failing schema tests**

| Test | Expected |
|---|---|
| `testOrderCannotHaveTwoLivePayments` | a second `pending` or `paid` payment for one order is rejected |
| `testOrderCanBePaidAgainAfterAFailure` | allowed when the first is `failed` |
| `testParticipantCannotHaveTwoLiveRegistrationsInADistance` | a second `pending` or `confirmed` one is rejected by `uq_registrations_distance_id_participant` |
| `testParticipantCanRegisterAgainAfterCancellation` | allowed when the first is `cancelled` |
| `testRegistrationIdentityMustMatchTheParticipant` | a different `birth_date` is rejected |
| `testPaymentHasAtMostOneRefund` | second is rejected |

- [ ] **Step 2: Run `make test`.** Expected: FAIL, the tables don't exist.
- [ ] **Step 3: Write the migration, the fixtures and the `waiver` field.** `down()` drops everything it added.
- [ ] **Step 4: Run `make test`, then migrate down and up once by hand.** Expected: PASS, and no error in either direction.
- [ ] **Step 5: Add D-19 to D-25 to `docs/decisions.md`** (including its summary table and count), note in D-5 that D-25 changed it, and apply the design changes listed above to `docs/design.md`.
- [ ] **Step 6: In `docs/requirements.md`,** change when to reconsider group checkout, under Deferred features, to "After plan 2, as plan 2b". Add the exception of D-25 to SYS-3 and NFR-7: a hold with a pending payment is kept until the payment is settled, 2 minutes at most. Make the same change to the hold rule in `CLAUDE.md`.
- [ ] **Step 7: Commit** `feat: schema for payments, registrations and emails`

---

### Task 2: Payment stand-in and Payments module

**Files:**
- Create: `stand-ins/payments/index.php`; in `backend/src/Payments/`: `PaymentProvider.php`, `HttpPaymentProvider.php`, `ProviderResult.php`, `ProviderUnavailable.php`, `Payment.php`, `PaymentStatus.php`, `PaymentStore.php`; `backend/tests/Support/FakePaymentProvider.php`
- Modify: `compose.yaml`, `backend/.env`, `backend/config/services.yaml`
- Test: `backend/tests/Payments/PaymentStandInTest.php`, `HttpPaymentProviderTest.php`, `PaymentStoreTest.php`

**Interfaces:**

```php
interface PaymentProvider
{
    /** @throws ProviderUnavailable If the result is unknown: the runner may have been charged. */
    public function charge(string $requestKey, int $amountCents, string $token): ProviderResult;

    /** Returns the final result. A key the provider never charged is refused from now on (D-19). */
    public function close(string $requestKey): ProviderResult;

    /** Repeating a refund key never refunds twice. */
    public function refund(string $refundKey, string $chargeKey, int $amountCents): void;
}

enum ProviderResult { case Charged; case Declined; case NeverCharged; }
```

- `Payment` (readonly): `id`, `orderId`, `requestKey`, `amountCents`, `status`, `requestId`
- `PaymentStore`:
  - `start(int $orderId, int $amountCents, string $requestKey): ?Payment`, with `next_check_at` 30 seconds ahead. Inserts with `ON CONFLICT (request_key) DO NOTHING` and returns null when the key is taken: a unique violation would put the key in PostgreSQL's log
  - `findByRequestKey(string $requestKey): ?Payment`
  - `latestForOrder(int $orderId): ?Payment`
  - `markPaid(int $id): bool` and `markFailed(int $id): bool`, false unless it was `pending`
  - `claimDue(): ?Payment`

**The stand-in** is one PHP file that keeps its data in SQLite, so killing the app doesn't affect it.

| Request | Answer |
|---|---|
| `POST /charges` `{key, amountCents, token}` | 200 `{"status": "charged"}` or `declined`. A repeated key gets its first answer. A closed key gets 409 `{"status": "closed"}` |
| `POST /charges/close` `{key}` | 200 with `charged`, `declined` or `closed`. The key is in the body, so it reaches no access log or error message |
| `POST /refunds` `{key, chargeKey, amountCents}` | 200. A repeated key gets 200 again. 404 if there is no such charge, 409 if it was already refunded with another key |
| `GET /totals` | `{"charges", "chargedCents", "refunds", "refundedCents"}`, for the tests in Task 8 |

| Token | Behaviour |
|---|---|
| `tok_ok` | Charges |
| `tok_declined`, or anything unknown | Declines |
| `tok_slow` | Charges, answers after 2 seconds |
| `tok_timeout` | Charges, answers after 8 seconds, longer than the app waits |
| `tok_lost` | Charges, then answers 500 |
| `tok_late` | Waits 3 seconds, then charges if the key is still open |

- [ ] **Step 1: Write the failing stand-in tests**, over HTTP against the container, as `NginxErrorTest` does with nginx
  - `testRepeatedKeyChargesOnce`: two `tok_ok` charges with one key raise `charges` by 1
  - `testParallelRequestsWithOneKeyChargeOnce`: 5 at once raise it by 1
  - `testClosedKeyIsRefusedWhenTheChargeArrivesLate`: send `tok_late` without waiting, close the key (`closed`), and the charge then answers 409
  - `testClosingAChargedKeySaysCharged`
  - `testRepeatedRefundKeyRefundsOnce`

- [ ] **Step 2: Write the stand-in and add its service**

Service `payments`, image `start-line-app`, `php -S 0.0.0.0:8080 /stand-in/index.php`, with `PHP_CLI_SERVER_WORKERS=20` because the built-in server otherwise answers one request at a time. Set `init: true` and `stop_signal: SIGTERM`, as `worker` does, and add a health check. `app` must not depend on it: the app has to run while it is down. Give SQLite a 5-second busy timeout, and commit before any delay except in `tok_late`.

- [ ] **Step 3: Write the failing client tests**, using Symfony's `MockHttpClient`

`charge` returns the matching result for `charged` and `declined`, and `NeverCharged` for a 409. It throws `ProviderUnavailable` for a 500, a timeout, a refused connection and a body that isn't the expected JSON. `close` maps `closed` to `NeverCharged`. `refund` throws for anything but 200.

- [ ] **Step 4: Implement `HttpPaymentProvider`.** `PAYMENT_PROVIDER_URL=http://payments:8080`. Use `max_duration: 5`; Symfony's `timeout` option only limits idle time. HttpClient sends nothing until the response is read, so read it inside the `try`.

- [ ] **Step 5: Write the failing store tests, then implement `PaymentStore`**

`markPaid` twice returns true, then false. `claimDue` returns a payment once it is due, then null, because claiming moves `next_check_at` forward 30 seconds:

```sql
UPDATE payments
SET next_check_at = :next
WHERE id = (
    SELECT
        id
    FROM payments
    WHERE status = 'pending'
        AND next_check_at <= :now
    ORDER BY next_check_at, id
    LIMIT 1
    FOR UPDATE SKIP LOCKED
)
RETURNING id, order_id, request_key, amount_cents, status, request_id;
```

The claim commits before the provider is called. If the worker dies, the payment is due again 30 seconds later. Two workers never claim the same one.

- [ ] **Step 6: Write `FakePaymentProvider`.** It records calls, and can be told to return a result, throw before charging, or charge and then throw. Services use it when `APP_ENV=test`.
- [ ] **Step 7: Run `make test`.** Expected: PASS.
- [ ] **Step 8: Commit** `feat: payment stand-in and payments module`

---

### Task 3: Start a payment

**Files:**
- Create: in `backend/src/Registration/`: `ParticipantDetails.php`, `CheckoutService.php`, `CheckoutOutcome.php`, `CheckoutResult.php`
- Modify: `HoldService.php`, `HoldExpirer.php`, `ReleaseOutcome.php`, `HoldController.php`, `ReleaseHoldCommand.php`, `composer.json` (require `symfony/string`, already installed indirectly), `docs/design.md` (the `POST /holds` steps, for kept holds)
- Create also: `backend/src/Registration/PayOrderCommand.php`, `app:order:pay`, so the race tests can start payments from separate processes. Here it calls `start`; Task 5 switches it to `pay`
- Test: `backend/tests/Registration/ParticipantDetailsTest.php`, `CheckoutStartTest.php`, `HoldConcurrencyTest.php`

**Interfaces:**
- Consumes: `PaymentStore`, `HoldExpirer::expire`
- Produces:
  - `ParticipantDetails::fromArray(array $data): ?self`, null if anything is invalid, with a `normalizedName` property
  - `CheckoutService::start(int $accountId, int $orderId, ParticipantDetails $participant, string $requestKey): CheckoutResult`
  - `CheckoutResult(CheckoutOutcome $outcome, ?Payment $payment = null)`
  - `CheckoutOutcome`: `Started`, `Existing`, `NotFound`, `HoldNotActive`, `AlreadyRegistered`, `RegistrationInProgress`, `KeyReused`
  - `ReleaseOutcome::PaymentPending`, answered as 409 `payment_pending` (D-16)

- [ ] **Step 1: Write the failing participant tests**

Valid: name 1 to 200 characters after trimming, birth date a real `YYYY-MM-DD` from 1900-01-01 to today, emergency contact name (1 to 200) and phone (3 to 30), `waiverAccepted` exactly `true`. A control character in any of them is refused: PostgreSQL rejects a NUL, which would be a 500. `2026-02-30` is refused: PHP rolls it over to March 2 instead of failing.

`testNormalizedNameIgnoresCaseSpacingAndAccentEncoding`: `"  ANA   Lima "` gives `ana lima`; `"José"` typed with one code point or two gives the same value. `Jose` stays different from `José`.

- [ ] **Step 2: Write the failing start tests**

| Test | Expected |
|---|---|
| `testStartsAPendingPaymentForTheLockedPrice` | `Started`; one `pending` payment and one `pending` registration; amount is the order's price even if the distance's price has changed |
| `testSameKeyReturnsTheSamePayment` | `Existing`, one row, also when that payment has `failed` |
| `testAnotherKeyWhilePendingReturnsTheFirst` | `Existing`, one row |
| `testRetryAfterFailureKeepsTheCorrectedName` | after `markFailed` and deleting the pending registration, as Task 4 will do, a new key and name: `Started`, two payments, one participant with the new name |
| `testOverdueHoldIsRefusedAndExpired` | `HoldNotActive`, spot returned |
| `testAnotherRunnersOrderIsNotFound` | `NotFound` |
| `testKeyFromAnotherOrderIsRefused` | `KeyReused`, with no detail about the other order |
| `testAlreadyRegisteredParticipantIsRefusedBeforePaying` | `AlreadyRegistered`, no payment |
| `testParticipantBeingPaidForElsewhereIsRefused` | another account's payment for the same person is `pending`: `RegistrationInProgress`; no payment and no participant saved, hold still active |
| `testSameParticipantInAnotherDistanceIsAllowed` | `Started` |
| `testReleaseIsRefusedWhileAPaymentIsPending` | `PaymentPending`, hold still active, count unchanged |
| `testReleaseWorksAfterAFailedPayment` | `Released` |
| `testOverdueHoldWithAPendingPaymentIsKept` | 1 minute after `expires_at`: `expire` returns false, hold `active`, count unchanged (D-25) |
| `testKeptHoldEndsAfterTwoMinutes` | 2 minutes after `expires_at`, payment still `pending`: hold `expired`, spot returned, payment and registration still `pending` |
| `testNoNewPaymentOnceTheTenMinutesAreOver` | the pending payment fails 1 minute after `expires_at`: a new key gets `HoldNotActive`, spot returned |
| `testKeptHoldCannotBeReleasedOrReplaced` | 1 minute after `expires_at`: `release` gives `PaymentPending`; `startHold` gives `HoldExists`, for the same distance too |

- [ ] **Step 3: Run `make test`.** Expected: FAIL.

- [ ] **Step 4: Implement `start`** as one transaction, in this order:

1. Find the order by ID **and** account: `NotFound`.
2. `SELECT … FROM holds WHERE order_id = :order FOR UPDATE`. This makes parallel requests for one order take turns.
3. If the key exists: `Existing` if it is for this order, otherwise `KeyReused`.
4. If the order's latest payment is `pending` or `paid`: `Existing`.
5. If the hold isn't active or is overdue: `HoldNotActive`. Expire an overdue one after the transaction ends, as `release` does.
6. Save the participant with `INSERT … ON CONFLICT (order_id) DO UPDATE`.
7. Reserve them (D-24): insert the `pending` registration with `ON CONFLICT (distance_id, normalized_name, birth_date) WHERE status IN ('pending', 'confirmed') DO NOTHING RETURNING id`. A plain insert that failed would abort the whole transaction in PostgreSQL. If no row comes back, read the other registration's status, roll everything back, and answer `AlreadyRegistered` if it is `confirmed`, otherwise `RegistrationInProgress`.
8. Call `PaymentStore::start`.

If two orders use one new key at the same moment, `PaymentStore::start` returns null for the second: roll the whole transaction back, so no participant or pending registration is left, and answer `KeyReused`.

- [ ] **Step 5: Block the release.** In `release`, check for a `pending` payment **after** the `UPDATE holds`, in the same transaction, and roll back if there is one. The `UPDATE` waits for a payment that is being started, and the next query then sees it. An overdue hold matches no `UPDATE`: if `expire` then leaves it `active`, it was kept, so answer `PaymentPending`, not `NotActive`.

- [ ] **Step 6: Keep a hold whose payment is pending (D-25).** In `HoldExpirer::expire`, after the `UPDATE holds` and in the same transaction: if the hold is less than 2 minutes overdue and its order has a `pending` registration, roll back and return false. Check after the `UPDATE`, for the same reason as in Step 5. The registration stands for the payment here, because this module can't query `payments`. In `startHold`, return an active hold as `Existing` only if it isn't overdue, otherwise answer `HoldExists`.

- [ ] **Step 7: Write the race test** `testReleaseRacingAPaymentStartNeverDoesBoth`, with real processes held at a gate as `RunsInParallel` does. Run it 10 times: each run ends with either a released hold and no payment, or an active hold and one pending payment. Moving the check before the `UPDATE` must make it fail.

- [ ] **Step 8: Write the race test** `testSameParticipantFromTwoAccountsStartsOnePayment`, also with real processes, 10 runs: one `Started`, one `RegistrationInProgress`, and one payment in total. Removing the unique index must make it fail.

- [ ] **Step 8b: Write the race test** `testOneNewKeyOnTwoOrdersStartsOnePayment`, with real processes, two accounts and two different participants: one `Started`, one `KeyReused`, and in total one participant, one pending registration and one payment. The losing order's hold stays active.

- [ ] **Step 9: Run `make test`.** Expected: PASS.
- [ ] **Step 10: Commit** `feat: start a payment for a held spot`

---

### Task 4: Finish a payment

**Files:**
- Create: `backend/src/Registration/RegistrationFinisher.php`, `FinishOutcome.php`, `PaymentCheckCommand.php`, `backend/src/Payments/RefundService.php`, `backend/src/Notifications/Outbox.php`
- Modify: `backend/src/Registration/CounterCheck.php`, `backend/src/Accounts/AccountRepository.php`, `backend/src/Events/EventCatalog.php`, `backend/src/Payments/PaymentStore.php`
- Test: `backend/tests/Registration/RegistrationFinisherTest.php`, `RegistrationConcurrencyTest.php`, `WorkerTest.php` (counter check)

**Interfaces:**
- Consumes: `PaymentStore`, `SpotCounter`, `HoldExpirer::expire`, `AccountRepository::emailFor(int $id): ?string`, new. The email stays out of `AccountUser`, which is saved in the session
- Produces:
  - `RegistrationFinisher::finish(Payment $payment, ProviderResult $result): FinishOutcome` with `Confirmed`, `Refunded`, `Failed`. Repeating it returns the first outcome.
  - `RefundService::create(int $paymentId, int $amountCents): void`
  - `Outbox::queue(string $recipient, string $subject, string $body): void`, to be called inside the caller's transaction
  - `app:payments:check`: exits with 1 if a `paid` payment has neither a confirmed registration nor a refund, a `pending` registration has no `pending` payment, a `pending` payment has no `pending` registration, or a refund is `refused` (added in Task 6). It reads payments, refunds and registrations in one repeatable-read transaction, as `CounterCheck` does, so a payment finishing between two queries isn't an error. It reaches `payments` and `refunds` through public methods of `App\Payments` (NFR-14)
  - `EventCatalog::distanceNames(array $distanceIds): array`, distance ID to event name, distance name and event date (moved here from Task 5)
  - The confirmation and refund emails name the event, distance, date, participant and amount

- [ ] **Step 1: Write the failing tests**

| Test | Expected |
|---|---|
| `testPaidInTimeConfirms` | payment `paid`, hold `used`, order `completed`, registration `confirmed`, one confirmation email, count **unchanged** |
| `testDeclinedOrNeverChargedKeepsTheHold` | payment `failed`, hold still `active`, pending registration gone, no email |
| `testParticipantCanBeRegisteredElsewhereAfterAFailure` | another account can then start a payment for the same person |
| `testLatePaymentTakesASpotThatIsLeft` | hold already `expired`: registration confirmed, count +1 (SYS-4, AT-4) |
| `testLatePaymentIsRefundedWhenSoldOut` | order `refunded`, one refund for the full amount, one refund email, count unchanged, no registration (AT-4) |
| `testPaymentSettledInTheExtraTimeConfirms` | sold-out distance, paid 1 minute after `expires_at`: confirmed on its own spot, no refund, count unchanged (D-25) |
| `testFailureInTheExtraTimeReturnsTheSpotAtOnce` | hold `expired` and count -1 as soon as `finish` returns |
| `testFinishingTwiceChangesNothing` | same outcome, one registration, one email |
| `testAFailureRollsEverythingBack` | make the email insert throw: payment and registration still `pending`, hold still `active` |
| `testCounterCheckIncludesRegistrations` | clean after confirm, late confirm, refund and expiry together |
| `testPaymentCheckFindsEachProblem` | each of the three problems above is reported |
| `testPaymentCheckIsNotFooledByAPaymentFinishedWhileItRuns` | finish a payment between its queries: no problem reported |

- [ ] **Step 2: Run `make test`.** Expected: FAIL.

- [ ] **Step 3: Implement `finish`** as one transaction:

1. Lock the order's hold with `FOR UPDATE`.
2. `markPaid` for `Charged`, otherwise `markFailed`. If it returns false, the payment was already finished: return its outcome and change nothing.
3. If it failed: delete the order's `pending` registration. Done. After the commit, call `HoldExpirer::expire` for the hold, which returns the spot at once if the 10 minutes are over and otherwise does nothing.
4. If the hold isn't active, call `takeSpot`.
5. If the hold was active or a spot was taken: registration `confirmed`, hold `used` if it was active, order `completed`, queue the confirmation email.
6. Otherwise the race is sold out: delete the pending registration, order `refunded`, create the refund, queue the refund email.

- [ ] **Step 4: Update `CounterCheck`** to compare the counter with active holds plus `confirmed` registrations, still in one repeatable-read transaction. A `pending` registration doesn't count: while its hold is active the hold does, and after that it has no spot. Update its comment, which says registrations don't exist yet.

- [ ] **Step 5: Write the concurrency tests**, with real processes and `RunsInParallel`
  - `testFinishRacingExpiry`: always `Confirmed` when a spot is left, count exactly 1
  - `testFinishingOnePaymentFromSeveralProcesses`: one registration, one email

- [ ] **Step 6: Run the concurrency tests 10 times, then `make test`.** Expected: PASS each time, with no deadlock in the database log.
- [ ] **Step 7: Commit** `feat: turn a payment into a registration or a refund`

---

### Task 5: Checkout API

**Files:**
- Create: in `backend/src/Registration/`: `PaymentController.php`, `PayResult.php`, `PayOutcome.php`, `PayOrderCommand.php`, `RegistrationReader.php`, `RegistrationController.php`
- Modify: `CheckoutService.php`, `OrderReader.php`, `backend/src/Events/EventCatalog.php`, `docs/design.md` (API section)
- Test: `backend/tests/Registration/PaymentApiTest.php`, `RegistrationApiTest.php`, `PaymentConcurrencyTest.php`

**Interfaces:**
- Consumes: `CheckoutService::start`, `PaymentProvider::charge`, `RegistrationFinisher::finish`
- Produces: `CheckoutService::pay(int $accountId, int $orderId, ParticipantDetails $participant, string $requestKey, string $token): PayResult`
- Produces: `PayResult(PayOutcome $outcome, ?int $registrationId = null)`. `PayOutcome` has one case per row of the answers below: `Confirmed`, `Pending`, `Failed`, `Refunded`, `HoldNotActive`, `AlreadyRegistered`, `RegistrationInProgress`, `KeyReused`, `NotFound`
- Consumes: `app:order:pay` from Task 3, now calling `pay`, and `EventCatalog::distanceNames` from Task 4

`POST /orders/{id}/payments`, with an `Idempotency-Key` header of 16 to 64 letters, digits or hyphens:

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
|---|---|
| Registered, now or by an earlier request | 200 `{"status": "confirmed", "registrationId": 1}` |
| Result not known yet | 202 `{"status": "pending"}` |
| Declined, or a repeat of a key whose payment failed | 402 `payment_failed` |
| Charged after the hold ended, and no spot was left | 409 `refunded` |
| `HoldNotActive`, `AlreadyRegistered`, `RegistrationInProgress`, `KeyReused` | 409 `hold_not_active`, `already_registered`, `registration_in_progress`, `key_reused` |
| Missing or invalid header or body | 422 `invalid_request` |
| Someone else's order | 404 `not_found` |

- [ ] **Step 1: Write the failing API tests**: one per row above, plus not signed in (401), signed in as an organizer (403), and:
  - `testLostAnswerIsPendingNotFailed`: the fake charges, then throws. Expect 202, payment `pending`, hold active
  - `testRepeatWhilePendingDoesNotCallTheProvider`: 202, and the fake saw one charge
  - `testFreeRaceGoesThroughTheSameSteps`: price 0 is confirmed with a payment of 0
  - `testNoTransactionIsOpenDuringTheCharge`: the fake checks `isTransactionActive()`
  - `testNothingPersonalIsLogged`: the log has no name, phone, token or request key
  - `testRepeatingARefundedPaymentSaysRefunded`: 409 `refunded`, not confirmed, although the payment is `paid`

- [ ] **Step 2: Implement `pay` and the controller.** Only `Started` calls the provider. On `ProviderUnavailable`, log the payment ID and answer 202: the worker settles it.

- [ ] **Step 3: Write the failing concurrency test (AT-2)** `testFiveIdenticalPaymentsChargeOnce`: 5 processes run `app:order:pay` for one order with one key, using `RunsInParallel` on the `payments` table. Let `FakePaymentProvider` also append each charge to a file named by an environment variable, because the processes share no memory. Expect one charge in the file, one payment, one registration, and every outcome `Confirmed` or `Pending`.

- [ ] **Step 4: Extend the reads**
  - `GET /orders/{id}` adds `payment` (`status`, or null), `refund` (`status`, or null) and `registrationId` (null until it is confirmed). It calls no provider.
  - `GET /registrations` lists the signed-in runner's registrations, including `pending` ones, newest first: `id`, `orderId`, `status`, `participantName`, `eventName`, `distanceName`, `eventDate`. Another runner's never appear.

- [ ] **Step 5: Run `make test`.** Expected: PASS.
- [ ] **Step 6: Update the API section of `docs/design.md`, then commit** `feat: pay for a held spot and list registrations`

---

### Task 6: Settle payments and send refunds

**Files:**
- Create: `backend/src/Shared/JobLoop.php`, `backend/src/Registration/PaymentSettler.php`, `ExternalWorkerCommand.php`, `backend/src/Payments/RefundRefused.php`, a migration for the refund status
- Modify: `WorkerCommand.php`, `backend/src/Payments/RefundService.php`, `PaymentCheckCommand.php`, `compose.yaml`, `compose.loadtest.yaml`, `Makefile` (`up` restarts both workers), `docs/design.md`
- Test: `backend/tests/Registration/PaymentSettlerTest.php`, `ExternalWorkerTest.php`, `backend/tests/Payments/RefundServiceTest.php`

**Interfaces:**
- Produces:
  - `JobLoop::run(array $jobs, int $rounds, OutputInterface $output): int` and `stopping(): bool`. A job is a name, an interval in seconds and a closure.
  - `PaymentSettler::settleDue(?\Closure $shouldStop = null): int`
  - `RefundService::sendDue(?\Closure $shouldStop = null): int`
  - `app:worker:external`, with the same `--rounds` option as `app:worker`

- [ ] **Step 1: Move the loop into `JobLoop`** without changing behaviour: signals, closing the connection after each job, logging failures, `--rounds`. Expected: every existing `WorkerTest` test passes with changes only to how the worker is constructed. Commit this alone: `refactor: share the worker loop`.

- [ ] **Step 2: Write the failing settle tests**

| Test | Expected |
|---|---|
| `testChargedPaymentIsConfirmed` | a payment left `pending` after a lost answer ends registered |
| `testNeverChargedPaymentFailsAndCanBeRetried` | `failed`, pending registration gone; a new key then succeeds |
| `testPaymentNotYetDueIsLeftAlone` | under 30 seconds old: no provider call |
| `testOneThatAlwaysFailsDoesNotBlockTheRest` | the oldest never gets an answer; the others are settled in the same round |
| `testRoundEndsWhenTheProviderIsDown` | 10 due, provider unavailable: three calls, not ten |
| `testUnansweredCallsThatAreNotInARowDoNotEndTheRound` | several bad ones ahead of good ones, never three in a row: every one is tried |
| `testARoundTriesEachPaymentOnceHoweverLongItTakes` | the clock moves past 30 seconds during the round: nothing is tried twice |
| `testCrashBetweenChargeAndRecord` | the fake charges, then the process dies before `finish`: settled as confirmed, one charge |

- [ ] **Step 3: Implement `settleDue`:** claim one, call `close`, call `finish`, repeat until nothing is left that was due when the round started (`claimDue` takes that time). End the round after 3 `ProviderUnavailable` in a row; any answer from the provider starts the count again. The claims already moved those payments back 30 seconds, so the next round starts with others. Log and skip any other exception.

- [ ] **Step 4: Write the failing refund tests, then implement `sendDue`** the same way, with a claim on `refunds.next_attempt_at`
  - `testRefundIsSentOnce`; `testCrashAfterRefundingRepeatsWithTheSameKey` (the stand-in refunds once)
  - `testRefundIsRetriedAfterTheProviderRecovers`
  - A refund the provider refuses (404 or 409) gets its own exception, `RefundRefused`, and becomes `refused`, a new status added by a new migration. It is logged as an error once and not claimed again. Someone settles it by hand: after a 404 they fix the cause and set it back to `pending`, after a 409 they confirm that the money went back and set it to `sent`. `app:payments:check` exits with 1 while there is one, and `GET /orders/{id}` shows it: `testRefusedRefundsDoNotEndTheRound`, `testRefusedRefundIsNotTriedAgainUntilSomeoneSetsItBack`, `testPaymentCheckReportsARefusedRefund`, `testOrderShowsARefusedRefund`

- [ ] **Step 5: Add `app:worker:external`** and its service `worker-external`, copied from `worker`. Settle and refund every 30 seconds. `app:worker` also logs one line a minute with the number and oldest age of pending payments, pending refunds, refused refunds and unsent emails (NFR-12). It gets these from public methods of `App\Payments` and `App\Notifications` (NFR-14).

- [ ] **Step 6: Include `request_id`** from the payment in every log line about it, so a runner's request can be followed into the worker. Test it.

- [ ] **Step 7: Run `make test`, then check by hand.** Check three cases through nginx:
  1. Pay with `tok_timeout`: 202 after about 5 seconds, `confirmed` on `GET /orders/{id}` within 90.
  2. Pay with `tok_timeout`, stop `payments` right after the 202, and start it again: `confirmed`, with one charge (`GET /totals`).
  3. Stop `payments`, pay (202), and start it again: the charge never arrived, so the payment ends `failed` (D-19). The hold stays if its time isn't up, and paying again works.

- [ ] **Step 8: Update `docs/design.md`, then commit** `feat: settle payments and send refunds in the background`

---

### Task 7: Send emails

**Files:**
- Create: `backend/src/Notifications/OutboxSender.php`, `MailTransportFactory.php`, `backend/config/packages/mailer.yaml`, a migration for the email status
- Modify: `composer.json` (`symfony/mailer` 7.4), `compose.yaml` (`mail`), `backend/.env`, `backend/.env.test`, `ExternalWorkerCommand.php`, `WorkerCommand.php`, `Outbox.php`, `AccountController.php`, `README.md`
- Test: `backend/tests/Notifications/OutboxSenderTest.php`, `backend/tests/Accounts/AccountApiTest.php`

**Interfaces:**
- Consumes: `Outbox::queue`, `JobLoop`
- Produces: `OutboxSender::sendDue(?\Closure $shouldStop = null): int`

- [ ] **Step 1: Write the failing tests**, with a fake transport

| Test | Expected |
|---|---|
| `testSendsAQueuedEmailOnce` | `sent`; a second round sends nothing |
| `testFailuresWaitLongerEachTime` | next attempt after 15, 30, 60, 120, 240, then 300 seconds at most |
| `testOneBadAddressDoesNotBlockTheRest` | the others are sent in the same round |
| `testRoundEndsWhenTheServerIsUnreachable` | 10 due: one attempt, not ten |
| `testRecipientIsNotLogged` | the log has the email's ID, the exception's class and the server's codes, never the address, including when sending fails |
| `testAPermanentRefusalIsNotTriedAgainUntilSomeoneSetsItBack` | 5.1.1: `refused` at once |
| `testATemporaryRefusalIsRetriedForADay` | 4.2.2: retried, and `refused` once the email is over 24 hours old |
| `testAnyOtherRefusalStaysPendingAndDoesNotEndTheRound` | such as 5.7.1, or 550 without an enhanced code: retried, however old |
| `testARefusedSenderOverSmtpRefusesNoEmail` | 5.1.1 in answer to `MAIL FROM`: retried |
| `testAnAddressTheMailerRejectsStaysPending` | retried; signup rejects such an address |
| `testAServerThatTurnsConnectionsAwayCostsNoAttempt` | greeting 554 or 450: nothing claimed, nothing marked |
| `testDoesNotConnectWhenNothingIsDue` | no connection |

- [ ] **Step 2: Implement `sendDue`.** End the round only when the server can't be reached; if it refuses one email, carry on with the next. An email becomes `refused` (D-27), a new status added by a new migration, only if the server refuses the recipient (`RCPT TO`) with an enhanced status code about their mailbox: at once if it is gone, and only after 24 hours if it is unavailable for now. Any other refusal, and an address the mailer itself rejects, stays `pending` and is retried. A refused email is logged as an error once and not claimed again, and `app:worker` reports the number and oldest age of refused emails. If anything is due, connect before each claim, so that an unreachable server costs no attempt and marks nothing. Claim one, which raises `attempts` and moves `next_attempt_at` forward, commit, send, mark `sent`. A crash after sending, a lost confirmation or a failure to mark it `sent` sends it twice, which D-8 accepts. Exceptions from the mailer can contain the address, so log their class and not their message.

- [ ] **Step 3: Add Mailpit** as service `mail`, with its web page on `127.0.0.1:8025`. Pin the newest stable version tag. `MAILER_DSN=smtp://mail:1025` with a 10-second timeout, and `null://null` in tests. Run the job every 5 seconds. Send from `no-reply@start-line.example`.

- [ ] **Step 4: Run `make test`, then check AT-6 by hand.** Stop `mail`, pay for a race (200), wait 10 minutes, start it. Expected: the email shows at `http://localhost:8025` within 5 minutes, and exactly once.

- [ ] **Step 5: Commit** `feat: send registration emails`

---

### Task 8: Pay during the rush, and crash it

**Files:**
- Create: `loadtest/crash-test.sh`, `loadtest/results/<date>-payments.md`
- Modify: `loadtest/rush.js`, `loadtest/run.sh`, `compose.loadtest.yaml`, `Makefile`, `loadtest/results/README.md`, `README.md`, `docs/design.md`, `CLAUDE.md` (commands)

**Interfaces:**
- Consumes: the checkout API, `app:counter:check`, `app:payments:check`, `GET /totals`
- Produces: `make loadtest PAY=1 TOKEN=tok_ok THINK_SECONDS=30`, and `make crashtest`

- [ ] **Step 1: Let winners pay.** With `PAY=1`, a runner who gets a hold waits a random time up to `THINK_SECONDS`, then pays for a participant named after their number. Thresholds: event and hold p95 stay under 1 second. Give the scenario a `gracefulStop` longer than `THINK_SECONDS` plus a payment, so k6 doesn't cut off runners who are waiting to pay. k6 sees only immediate 200s, so after the rush `run.sh` waits until no payment is pending, then fails unless the confirmed registrations in the database equal the number of spots. Report payment p95 without a threshold. Start each run with an empty stand-in, and run both checks at the end.

- [ ] **Step 2: Run AT-1 and record it**, 60-second rush, normal stack values (`WORKERS=20 MAX_CONNECTIONS=100`), 3 runs each:

| Run | Question it answers |
|---|---|
| `PAY=0` | Has anything slowed down since `2026-12-29-persistent-connections.md`? |
| `PAY=1 TOKEN=tok_ok` | Does AT-1 pass? |
| `PAY=1 TOKEN=tok_slow` | What does a 2-second provider do to browsing and holds? |
| `PAY=1 TOKEN=tok_slow THINK_SECONDS=0` | The worst case |

Expect the last one to miss the target. 500 payments of 2 seconds need 1,000 worker-seconds, and 20 workers would spend 50 seconds on nothing else. **If `tok_slow` misses NFR-5, stop and show Gui the numbers.** Don't fix it in this plan. The options to compare are a separate PHP-FPM pool for payments, or moving the call to the worker (D-7).

- [ ] **Step 3: Write `crash-test.sh` (AT-5)**

Run the rush with a mix of `tok_ok`, `tok_slow` and `tok_lost`. At 10 seconds, `docker compose kill` the app and both workers with SIGKILL, then start them again. Wait up to 5 minutes until no payment, refund or email is pending. Failed k6 requests are expected and don't fail this test. It passes when:

- `app:counter:check` and `app:payments:check` both exit with 0
- `charges` on the stand-in equals the number of `paid` payments, and `refunds` equals the number of `sent` refunds
- No distance is over capacity

- [ ] **Step 4: Prove the test can fail.** Disable `settleDue`, run it, and expect a failure. Restore it.

- [ ] **Step 5: Run `make crashtest` 3 times.** Expected: PASS each time. Record how many payments were pending at the crash; if it was 0 in every run, raise the share of `tok_slow` and run again.

- [ ] **Step 6: Write up the results** with their conditions, update the README's status and results, add the slow-provider finding to D-7, and update the risks in `docs/design.md`.

- [ ] **Step 7: Commit** `test: pay during the rush and recover from a crash`

---

## Left for later

- **Plan 2b, group checkout, comes next, before plan 3:** one order for several participants in one distance, all or nothing. It is called 2b so that references to plans 3 and 4 in `docs/` stay correct. Don't prepare for it in this plan: one participant per order (D-10) still holds here.
- **Plan 3:** cancelling a registration (needs `RefundService::create`, `Outbox::queue` and `releaseSpot`), and whether an organizer can edit a waiver that people have accepted.
- **Plan 4:** the page that shows "We're confirming your payment" and polls `GET /orders/{id}`.
- **Not planned:** webhooks (D-22), partial refunds, and treating `Jose` and `José` as the same person.
