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
