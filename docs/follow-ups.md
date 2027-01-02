# Follow-ups from plan 2

Small items postponed while building payment and confirmation. The final review
of the branch found that none of them blocks the merge. Larger items are
elsewhere: "Deferred features" in `requirements.md` and "Risks" in `design.md`.

## With a later plan or milestone

| Item | When |
|---|---|
| Add a full index on `payments (order_id)`: reading an order's latest payment can't use the partial index | Before plan 4 makes pages poll `GET /orders/{id}` |
| Test `uq_participants_order_id`, `uq_registrations_participant_id`, the request key constraints and the amount and status checks | Plan 2b, which changes some of them |
| Have `app:payments:check` report a refund whose registration is `confirmed` | Plan 3 |
| Check again that no logged database error can quote personal data | Plan 3 |
| Refuse invisible characters in names, which get past the duplicate check | Before a public demo |
| Read the body before treating a 404 or 409 from a refund as refused (D-26) | With a real payment provider |

## From the payment pool (D-36)

| Item | When |
|---|---|
| Run several copies of `app:worker:external`, so unanswered payments and emails clear faster. Each copy uses one more database connection while it works, and one to the mail server. First lengthen the 15-second first claim on an email: a slow mail server can take longer, and a second copy could send it again. It doesn't help while the provider never answers | With a real payment provider, or when payments stay `pending` for over 5 minutes |
| `payment-pool.sh` shows the logs only when it exits with status 1 | Later |
| `PaymentSessionTest` doesn't show the server's output when a connection is dropped | Later |
| The number of payment workers, 30, is written in both `fpm-pool.conf` and `loadtest/common.sh` | Later |

## Tests

- The log test covers no decline, refund or 500 answer.
- The retry test for participant details checks only the name.
- `close` is tested for one unknown answer only.
- No test runs a migration's `down()`.
- No test fails the SMTP EHLO, login or RSET step.
- The external worker's stop and memory checks run only while it is idle.
- The load test doesn't fail on refused emails, and measures NFR-3 from the end
  of the rush instead of from each payment.

## Tidying

- The refused email log line doesn't say whether the recipient was refused.
- Comments: an overlong line in `WorkerCommand`, refused emails missing from one
  in `WorkerTest`, and `DATA` expecting 354 missing from `OutboxSender`.
- Some SQL in the stand-in, the tests and the load scripts doesn't follow the
  layout rule.
- `loadtest/results/2027-01-01-payments.md` says its scripts were committed with
  it. They changed in `891b2c2`.

## Accepted for now

- The payment stand-in accepts a reused refund key with another charge, and
  doesn't compare amounts. The app does neither.
- `paymentToken` has no maximum length. It is never stored.
- A repeated payment request whose saved result can't be read answers 500.
  Repeating it is safe.
- `app:payments:check` loads every registration into memory. It is run by hand.
