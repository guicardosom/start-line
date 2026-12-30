# Baseline before persistent connections: the 5 s rush

Dec 29, 2026. Same computer as `2026-12-28-baseline.md`. 5,000 runners in 5 s for
500 spots, `main` at `6dd3726`, 60 PHP workers, `max_connections` 150. Every
request opens its own database connections.

`make loadtest ARRIVAL_SECONDS=5`, three runs one after another, 30 s apart.

| | Run 1 | Run 2 | Run 3 |
| --- | --- | --- | --- |
| p95 `GET /events/{id}` | 6.62 s | 6.85 s | 6.71 s |
| p95 `POST /holds` | 7.61 s | 7.60 s | 7.71 s |
| Failed requests | 0% | 0% | 0% |
| Dropped runners | 0 | 0 | 0 |
| Rush, first request to last answer | 19.6 s | 19.8 s | 19.8 s |
| Database connections opened | 15,009 | 15,009 | 15,009 |
| Peak connections | 87 | 82 | 105 |
| Peak lock waits | 24 | 21 | 34 |
| Time spent running statements | 61 s | 76 s | 80 s |
| App CPU, average | 592% | 580% | 585% |
| Database CPU, average | 502% | 505% | 505% |
| Machine CPU, average | 98% | 98% | 98% |
| Holds / counter check | 500 / clean | 500 / clean | 500 / clean |

The runs fail only on the two latency thresholds. Peak connections and lock waits
come from one sample a second, so they are lower bounds.

These are faster than the Dec 28 runs (p95 7.1 to 7.8 s for the event page and 8.7
to 9.5 s for holds). Why has not been investigated, so compare the persistent
connection runs with this file, not with the older one.
