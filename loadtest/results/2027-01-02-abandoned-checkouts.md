# Abandoned checkouts (AT-3), Jan 2, 2027

500 runners took all 500 spots. 300 paid and 200 walked away. 500 other runners
then asked for a spot every 1 to 2 seconds. Same computer as the other results
(12 CPUs, 15 GiB in WSL), with the normal stack's 20 PHP workers and 100
connections. `make abandontest`, 3 runs.

| Run | First abandoned spot taken again, after expiry | Last | "Sold out" answers meanwhile |
| --- | --- | --- | --- |
| 1 | 5.0 s | 6.0 s | 19,512 |
| 2 | 6.0 s | 6.0 s | 19,558 |
| 3 | 5.1 s | 6.1 s | 19,591 |

Every run passed: all 200 holds expired, exactly 200 other runners got a spot,
none before the holds expired, and the counter and payments checks found nothing.
NFR-7 allows 30 seconds.

A run with hold expiry switched off in `app:worker` failed: no spot was taken
again.

- The three runs don't cover the worst case. The worker looks every 10 seconds,
  so the wait depends on when a hold expires between two looks. The script starts
  each run the same way, so all three landed at a similar point. A hold that
  expires just after a look waits about 10 seconds.
- All 200 holds expired at the same moment, which is harder than real abandonment.
- The expiry was moved to 30 seconds ahead in the database instead of waiting 10
  minutes.
