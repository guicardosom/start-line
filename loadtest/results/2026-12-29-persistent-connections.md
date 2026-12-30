# Persistent database connections (D-18)

Dec 29, 2026. Compare with `2026-12-29-before-persistent-connections.md`: same
computer, same commands. The one change: PHP-FPM workers keep the main database
connection between requests. The session connection still opens on each request
that needs it, and the sign-in lock has its own (the rush has no sign-ins).

## 5,000 runners in 5 s (60 workers, `max_connections` 150)

| | Before (3 runs) | Run 1 | Run 2 | Run 3 |
| --- | --- | --- | --- | --- |
| p95 `GET /events/{id}` | 6.6 to 6.9 s | 2.16 s | 2.41 s | 2.51 s |
| p95 `POST /holds` | 7.6 to 7.7 s | 2.73 s | 2.86 s | 2.73 s |
| Rush, first request to last answer | 19.6 to 19.8 s | 10.0 s | 10.4 s | 10.2 s |
| Database connections opened | 15,009 | 5,007 | 5,006 | 5,008 |
| Peak connections | 82 to 105 | 118 | 118 | 110 |
| Peak lock waits | 21 to 34 | 45 | 0 | 43 |
| Time spent running statements | 61 to 80 s | 106 s | 104 s | 123 s |
| App CPU, average | 580 to 592% | 561% | 563% | 559% |
| Database CPU, average | 502 to 505% | 450% | 448% | 456% |
| Machine CPU, average | 98% | 95% | 95% | 95% |
| Failed requests | 0% | 0% | 0% | 0% |
| Holds / counter check | 500 / clean | 500 / clean | 500 / clean | 500 / clean |

The runs still fail on the two latency thresholds. Peak connections and lock waits
come from one sample a second, so they are lower bounds; run 2's zero means no
sample caught a wait.

The rush took about half as long. This is more than the roughly 30% of CPU that
connecting was estimated to cost in `2026-12-28-baseline.md`. The difference has
not been investigated, and neither has the higher statement time.

## 5,000 runners in 60 s (20 workers, `max_connections` 100), one run

p95 4.5 ms for the event page and 13.8 ms for holds, 0% failed requests, 500
holds, counter check clean. 5,012 connections opened, 22 at the peak.

## After a database restart

Checked by hand on the normal stack, with `GET /health` sent one request at a
time: of 100 requests after restarting the database, 20 got 500, one for each of
the 20 workers. The next 100 all got 200.

## A crashed request

Checked with a throwaway script on PHP's built-in server: a request that ran out
of memory holding a transaction, an advisory lock and a `SET` setting. The next
request got the same connection. The transaction had been rolled back, but the
lock was still held and the setting still applied.
