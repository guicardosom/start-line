# Follow-ups

Small postponed items. Larger items are elsewhere: "Deferred features" in
`requirements.md` and "Risks" in `design.md`.

Every section but "From the payment pool" comes from plan 2, building payment and
confirmation. The final review of that branch found that none of those items
blocks the merge.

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
| Run several copies of `app:worker:external`, so unanswered payments and emails clear faster. Each copy uses one more database connection while it works, and one to the mail server. First lengthen the 15-second first claim on an email: a slow mail server can take longer, and a second copy could send it again. While the provider never answers, it doesn't help payments or refunds; emails still clear faster | With a real payment provider, or when payments stay `pending` for over 5 minutes |
| `payment-pool.sh` shows the logs only when it exits with status 1 | Later |
| `PaymentSessionTest` doesn't show the server's output when a connection is dropped | Later |
| The number of payment workers, 30, is written in both `fpm-pool.conf` and `loadtest/common.sh` | Later |
| Measure a rush of sign-ins while payments are slow | Later |
| nginx's own 502 and 504 have no `X-Request-Id`, so they can't be matched to the app's log | Later |
| nginx's connection slots (1024 per nginx process) are shared by both pools | Before running on a host with one or two CPUs |
| `make test` doesn't check the real pool size of 30 | Later |
| The payment route's `\d` also matches non-ASCII digits, which nginx's `[0-9]` doesn't send to the payment pool | Later |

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
