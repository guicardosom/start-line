# A separate pool for payments: design

Jan 2, 2027. Approved by Gui in conversation on the same day. Builds D-36.

## Why

A PHP worker does nothing else while it waits for the payment provider. With a provider that
takes 2 seconds, the 20 shared workers fill up with payments, and event pages and holds took
about 18 seconds in the load test (NFR-5 allows 1). Payments should only slow down payments.

**Goals**

- NFR-5 holds during the rush while the provider takes 2 seconds.
- New requirement **NFR-17**: in the rush of NFR-4, when runners take up to 30 seconds to fill in
  the form and the provider answers in 2 seconds, every payment request is answered within 10
  seconds, the provider's time included.
- PostgreSQL stays at `max_connections=100`.

**Not goals:** a provider slower than 2 seconds, a rush in which everyone pays at once, and
settling unanswered payments faster. What happens then is recorded below.

## Approaches

| Approach | Trade-off |
| --- | --- |
| **30 extra workers in a pool of their own (chosen)** | Event pages and holds keep their 20. More database connections |
| Split the existing 20 | No extra connections, but 10 payment workers mean waits over 60 seconds |
| Move the provider call to the background worker | Frees web workers, but one call at a time needs about 17 minutes for 500 payments, and a page that polls |

The simulated longest wait, averaged over 200 runs of the load test's rush:

| Payment workers | 2 s provider | 2 s, everyone pays at once | 5 s provider |
| --- | --- | --- | --- |
| 20 | 20 s | 44 s | 95 s |
| 25 | 11 s | 34 s | 70 s |
| **30** | **5 s** | 28 s | 55 s |

So NFR-17 depends on people taking time over the form, which is why it says so.

## The pool

- A second PHP-FPM pool, `payments`, in the `app` container: 30 static workers on port 9001.
  The `www` pool keeps its 20 on port 9000. No new container.
- nginx sends the payment URL, `/orders/{id}/payments`, to it, and everything else to `www`.
  The same URL behind `/index.php` counts too, or it would be a way around the pool.
- Both pools share the CPU. That is fine here: a payment worker mostly waits.

## Close the session before paying

Each request has two database connections: its worker's own, kept between requests (D-18), and
one for the session. 50 workers with two each would reach the limit of 100. So the payment
controller saves and closes the session before it starts the payment. A waiting payment then
holds one connection.

Symfony's security writes the signed-in user to the session again when the response is sent.
Tried on Jan 2, 2027, in throwaway containers:

| | Connections for the session while waiting | Runner signs out in another tab meanwhile |
| --- | --- | --- |
| As it is now | 1 | Stays signed out |
| Close, and let Symfony reopen it | 0 | **Signed back in by the payment's response** |
| **Close, and skip the second write (chosen)** | 0 | Stays signed out |

In the second row the session is gone when Symfony reopens it, so PHP makes a new one and
Symfony puts the signed-in user in it. Skipping the write loses nothing: the user hasn't changed,
and closing the session already extends its 2 hours.

Symfony has no setting for this. The controller removes the request attribute
`_security_firewall_run`, without which Symfony doesn't write. The attribute is internal, so a
test fails if an upgrade renames it: signing out while paying must stay signed out.

**Alternative if this stops working:** keep the session open and raise `max_connections`.

**Connections to expect:** about 75 at the peak: 50 workers, 20 sessions in the `www` pool, 2
background workers and a few short ones. All 50 workers opening a session at the same instant
would pass 100, which is unlikely, so the real peak is measured.

## When nginx gives up

nginx waits 60 seconds for PHP. A payment that queues longer gets a 504, but **it is still in the
queue: PHP processes it later and may charge the runner**. nginx answers 502 when PHP itself
fails, which can also be after the charge.

- For the payment URL only, both answers keep their status code and become JSON:
  `{"error":"payment_result_unknown"}`. Other URLs keep nginx's own page. What the client should do,
  retry with the same key, goes in the API section of `docs/design.md`.
- The payment URL must still answer a body over 1 MB with the JSON 413. nginx inherits
  `error_page` from the server only if a location has none of its own, so the payment location
  repeats that line.
- **Retrying with the same key is safe** in every order of events. The first request to lock the
  order's hold saves the payment. The other finds it and gets its result, or 202 while it is
  pending. If the hold ended before either ran, nobody is charged.
- **The 10 minutes are checked when PHP starts the payment, not when the runner clicks.** A
  payment that queues past the end of its hold gets 409 `hold_not_active` and isn't charged, even
  if the runner pressed Pay in time. With NFR-17 met, this only concerns the last 10 seconds of a
  hold.
- A runner who never retries is covered too: the payment finishes without them, and they get the
  email.

## With a 5-second provider

**The queue.** 30 workers finish 6 payments a second. The last runner waits about 55 seconds,
just inside nginx's 60, so a few could still get the 504. If everyone pays at once it is about 79 seconds, and about 140 of 500 get
the 504.

**Unanswered payments.** Our app stops waiting after 5 seconds and answers 202, so above that
payments stay `pending` although most were charged. One external worker settles them, one call
at a time, and a round ends after 3 unanswered calls in a row (D-28). The first estimate, 40
minutes, was only one of these cases (500 pending payments, simulated):

| The provider, when asked to close a payment | Settled | Past the end of their hold |
| --- | --- | --- |
| Answers at once | All, within about 2 minutes | 0 |
| Takes 2 seconds | All, after about 18 minutes | About 180 |
| Takes just under 5 seconds | All, after about 42 minutes | About 365 |
| Gives no answer half of the time | All, after almost 2 hours | About 450 |
| Never answers in time | **None.** Each round stops after 3 calls, until the provider recovers | All 500 |

NFR-3 allows 5 minutes, so only the first case meets it.

**What runners see.** A hold with a pending payment is kept for 2 minutes after its 10 (D-25).
Then its spot can be sold to someone else. When the payment is settled at last, a runner who was
charged is registered if a spot is left, and **refunded if it was resold** (SYS-4). Until then
they only see "We're confirming your payment". While the provider doesn't answer, refunds wait
too.

The pool doesn't cause this and doesn't solve it. It goes into `docs/design.md` under Risks.

## Likely follow-up, not built

Run several copies of `worker-external`. Claims already give each copy different work.

- **Settling:** with a close of just under 5 seconds, 4 copies would finish in about 12 minutes
  with no hold lost, and 9 in about 6. It doesn't help when the provider never answers.
- **Emails:** a backlog clears faster, each copy with its own connection to the mail server.
  **One thing must change first:** an email's first claim lasts 15 seconds, and a slow mail server
  can take longer (10 seconds for each answer). A second copy could then send the same email
  again. The first claim must outlast the slowest send. Payments and refunds are fine: their
  claims last 30 seconds and a call at most 5.
- **Database connections:** one more per copy while it works.

**Revisit when** a real provider is used, or payments stay pending for over 5 minutes.

## Measuring

The same load test before and after, 3 runs each: 5,000 runners in 60 s, 500 spots, `tok_slow`, 20
`www` workers, 100 connections. Between them, one run with the session closed early but without the pool,
to see what that does to the connections by itself. Afterwards, one run with a fast provider, and
one in which the provider never answers a charge in time, to check the queue estimate. That last one
may have a few 504s. They are counted, and every payment that was charged must still end in a
registration or a refund.

- **The stand-in must not be the bottleneck.** It has as many processes as there are `www`
  workers, 20, so it could answer only 10 slow payments a second whatever our pool does. It gets
  60, in the runs before the change too.
- Connections are sampled 5 times a second instead of once, and refused connections are counted
  in PostgreSQL's log.
- **The limit to stay under is 97, not 100.** PostgreSQL keeps 3 connections for superusers. Our app
  could use all 100, because the `postgres` image makes `POSTGRES_USER` a superuser, but in a real
  deployment it would be a normal user and get 97.

**Stop and show Gui the numbers, changing nothing else, if** a payment takes over 10 seconds, or
the peak reaches 97 connections, or any connection is refused.
