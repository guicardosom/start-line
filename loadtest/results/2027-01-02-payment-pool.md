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
