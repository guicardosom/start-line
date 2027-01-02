# A pool of PHP-FPM workers for payments

Jan 2, 2027. Same computer as `2026-12-28-baseline.md` (Ryzen 5 7600X, 12 logical CPUs,
15 GiB for WSL2; Docker 29.10.2). The design is in
`docs/superpowers/specs/2027-01-02-payment-pool-design.md` (D-36).

## Before

The application and the load test scripts are at `4019d9c`: one pool of 20 PHP-FPM workers
serves every request. `max_connections` is 100. The payment stand-in now has 60 processes
(20 before), so it isn't what payments wait for, and connections are sampled five times a
second.

5,000 runners in 60 s for 500 spots. A winner waits a random time of up to 30 s before paying,
and the provider takes 2 seconds. Three runs, one after another, at least 30 s apart:

```
make loadtest WORKERS=20 MAX_CONNECTIONS=100 PAY=1 TOKEN=tok_slow
```

| | Run 1 | Run 2 | Run 3 | Target |
| --- | --- | --- | --- | --- |
| p95 `GET /events/{id}` | 18.12 s | 18.25 s | 17.71 s | under 1 s (NFR-5) |
| p95 `POST /holds` | 17.96 s | 17.37 s | 17.41 s | under 1 s (NFR-5) |
| p95 payment | 20.21 s | 20.38 s | 19.70 s | |
| Longest payment | 20.72 s | 20.87 s | 20.46 s | under 10 s (NFR-17) |
| Event and hold requests over 1 s | 83% | 84% | 85% | |
| Failed requests | 0% | 0% | 0% | |
| Peak connections | 42 | 42 | 42 | |
| Refused connection attempts | 0 | 0 | 0 | 0 |
| Confirmed registrations | 500 | 500 | 500 | 500 |
| Charges / `paid` payments | 500 / 500 | 500 / 500 | 500 / 500 | equal |
| Counter and payments checks | clean | clean | clean | clean |
| Result | **fail: latency** | **fail: latency** | **fail: latency** | |

The share of requests over 1 s is counted from the request times in `nginx.log`; the other
times are k6's. For comparison, `2027-01-01-payments.md` measured about the same with 20
processes in the stand-in: a p95 of about 18 s for the event page and 20 s for a payment.

## Session closed, no pool

The application is at `d8b49ce`: a payment closes its session before it calls the provider (D-37).
Everything else is as in "Before", with the same command. **One run**, to see what this change does
to the connections by itself.

| | Before (3 runs) | Session closed (1 run) |
| --- | --- | --- |
| Peak connections | 42 | 39 |
| Connections in the middle sample (median) | 41 | 22 |
| Samples with 40 connections or more | 76% | 0% |
| Refused connection attempts | 0 | 0 |
| p95 `GET /events/{id}` | 17.7 to 18.3 s | 19.5 s |
| p95 `POST /holds` | 17.4 to 18.0 s | 18.9 s |
| p95 payment | 19.7 to 20.4 s | 21.5 s |
| Longest payment | 20.5 to 20.9 s | 22.0 s |
| Confirmed registrations | 500 | 500 |
| Charges / `paid` payments | 500 / 500 | 500 / 500 |
| Counter and payments checks | clean | clean |
| Result | **fail: latency** | **fail: latency** |

- **While payments wait, connections fall by almost half**, from 41 to 22: one for each of the 20
  workers, and 2 others.
- **The peak hardly changes, because payments don't cause it now.** It came about 2 seconds after the
  last payment was answered, when all 20 workers went through the event and hold requests that had
  queued behind the payments. Those still use two connections each.
- **Latency still fails, as expected:** payments still take up all the workers. This run was about 1
  second slower than the three before. The quickest payment took the same time in all four (2.02 s), so
  closing the session doesn't make a payment slower. Runners pay after a random wait, so runs differ,
  but one run can't show whether that explains the second.

## With the pool

The application and the load test scripts are at `470e0c9`: payments have 30 PHP-FPM workers of
their own (D-36), and the other requests keep 20. `max_connections` is 100, and the computer and
the stand-in are the same. The command is the one in "Before". Three runs:

| | Run 1 | Run 2 | Run 3 | Target |
| --- | --- | --- | --- | --- |
| p95 `GET /events/{id}` | 4.07 ms | 4.12 ms | 4.08 ms | under 1 s (NFR-5) |
| p95 `POST /holds` | 12.80 ms | 12.58 ms | 12.37 ms | under 1 s (NFR-5) |
| p95 payment | 5.38 s | 5.29 s | 5.26 s | |
| Longest payment | 5.67 s | 5.60 s | 5.48 s | under 10 s (NFR-17) |
| Event and hold requests over 1 s | 0% | 0% | 0% | |
| Failed requests | 0% | 0% | 0% | |
| Peak connections | 54 | 54 | 55 | under 97 |
| Refused connection attempts | 0 | 0 | 0 | 0 |
| Confirmed registrations | 500 | 500 | 500 | 500 |
| Charges / `paid` payments | 500 / 500 | 500 / 500 | 500 / 500 | equal |
| Counter and payments checks | clean | clean | clean | clean |
| Result | pass | pass | pass | |

**NFR-5 and NFR-17 are met in this rush:** a provider that takes 2 seconds, and runners who take
up to 30 seconds to pay.

### Connections in the three stages

| | Before (3 runs) | Session closed (1 run) | With the pool (3 runs) |
| --- | --- | --- | --- |
| Peak connections | 42, 42, 42 | 39 | 54, 54, 55 |
| Connections in the middle sample (median) | 41, 41, 41 | 22 | 52, 52, 52 |
| Samples with 40 connections or more | 76%, 77%, 76% | 0% | 92%, 92%, 92% |
| Refused connection attempts | 0, 0, 0 | 0 | 0, 0, 0 |

- **The pool costs connections.** The middle sample rose from 22 to 52 and the peak from 39 to
  54 or 55, which is 12 or 13 more than before either change.
- **The count fits one connection for each worker.** Each of the 50 workers keeps one open between
  requests (D-18). The samples start at 21, before the first payment, and pass 50 once payments
  are under way. The middle sample, 52, is the 50 workers and 2 others. The samples count
  connections, not who holds them.
- **Likely, few sessions were open at once.** A request opens a second connection for its session
  only while it uses it, and a payment closes it before it waits (D-37). The peak was 2 or 3 above
  the middle sample.
- **If all 50 workers had their session open at once,** there would be over 100 connections,
  more than the limit. No sample came near that. Samples are taken five times a second, so a very
  short peak could be missed.

### Estimates and measurements

The estimates are from the design document
(`docs/superpowers/specs/2027-01-02-payment-pool-design.md`). The payment times there are
simulated, averaged over 200 runs of the rush.

| | Estimated | Measured |
| --- | --- | --- |
| Longest payment, provider takes 2 s | about 5 s | 5.67, 5.60 and 5.48 s |
| Longest payment, provider never answers a charge in time | about 55 s | 54.33 s (1 run) |
| Peak connections | about 75 | 54, 54 and 55 |

The 55 s estimate is for a 5-second provider. In the run, the stand-in took 8 seconds to answer a
charge, and the app stops waiting after 5, so each payment kept a worker for 5 seconds.

The estimate of 75 counted the 50 workers, 20 sessions in the `www` pool, 2 background workers and
a few short connections. No sample showed that many connections. The samples count connections,
not sessions. The likely reason is that few sessions were open at once, because event pages and
holds were answered in milliseconds.

## A fast provider, and one that never answers in time

One run each, with the pool, and the same command with `TOKEN=tok_ok` or `TOKEN=tok_timeout`. With
`tok_timeout` the stand-in charges, answers too late, and answers `close` at once.

| | `tok_ok` | `tok_timeout` |
| --- | --- | --- |
| p95 `GET /events/{id}` | 4.03 ms | 4.02 ms |
| p95 `POST /holds` | 12.25 ms | 12.34 ms |
| p95 payment | 26.82 ms | 52.86 s |
| Longest payment | 43 ms | 54.33 s |
| Payment answers | 500 × 200 | 500 × 202 |
| 504 / 502 answers | 0 / 0 | 0 / 0 |
| Peak connections | 55 | 54 |
| Refused connection attempts | 0 | 0 |
| Confirmed registrations | 500 | 500 |
| Charges / `paid` payments / refunds | 500 / 500 / 0 | 500 / 500 / 0 |
| Counter and payments checks | clean | clean |
| Result | pass | **fail: payment time**, as expected |

- **A fast provider is as before.** On Jan 1, 2027, the event page and holds had a p95 of about 4
  and 12 ms (`2027-01-01-payments.md`).
- **`tok_timeout` fails only the 10-second payment threshold.** NFR-17 is about a 2-second
  provider. Every payment was answered 202 `pending`.
- **There were no 504s.** The longest request took 54.33 s, under nginx's 60.
- **Every charge ended in a registration.** Nothing was pending 39 s after the script began to
  wait at the end of the rush. The stand-in had 500 charges, 500 payments were `paid` and none
  `failed`, and 500 registrations were confirmed, with no refunds. `app:payments:check` passed. The
  longest payment took 60.7 s from start to finish.

## Crash and abandoned checkouts

One run each of `make crashtest` and `make abandontest`, with the pool. Both passed.

- **Crash:** 50 payments and 33 emails were pending at the crash, and all 50 of those payments had
  been charged. Nothing was pending 21 s after the script began to wait. 456 payments were
  `paid` and 456 registrations confirmed. The crash caused no refunds, so this run says nothing
  about refunds.
- **Abandoned checkouts:** the 200 abandoned spots were taken again between 5.8 and 6.8 s after
  their holds expired.

## Limits of these numbers

Everything ran on one computer, with a local stand-in, so these aren't production numbers. The
`tok_ok` and `tok_timeout` runs were made once, not three times. Connections are samples.
