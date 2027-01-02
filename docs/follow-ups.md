# Follow-ups from plan 2

Small items postponed while building payment and confirmation. The final review
of the branch found that none of them blocks the merge. Larger items are
elsewhere: "Deferred features" in `requirements.md`, "Risks" in `design.md`, and
D-36 (a separate PHP-FPM pool for payments).

## With a later plan or milestone

| Item | When |
|---|---|
| Add a full index on `payments (order_id)`: reading an order's latest payment can't use the partial index | Before plan 4 makes pages poll `GET /orders/{id}` |
| Test `uq_participants_order_id`, `uq_registrations_participant_id`, the request key constraints and the amount and status checks | Plan 2b, which changes some of them |
| Have `app:payments:check` report a refund whose registration is `confirmed` | Plan 3 |
| Check again that no logged database error can quote personal data | Plan 3 |
| Refuse invisible characters in names, which get past the duplicate check | Before a public demo |
| Read the body before treating a 404 or 409 from a refund as refused (D-26) | With a real payment provider |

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

- `CLAUDE.md` (Layout and module rule) and the README layout leave out
  `App\Payments`, `App\Notifications` and `stand-ins/`.
- The README points the slow provider problem to D-7 instead of D-36.
- The `PaymentStore` docblock says nothing else queries `payments`, but
  `RefundService` does.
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
