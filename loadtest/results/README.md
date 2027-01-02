# Load test results

## Running it

```
make up                          # once
make loadtest                    # 5,000 runners in 60 s for 500 spots
make loadtest RUNNERS=200 SPOTS=20 ARRIVAL_SECONDS=5
make loadtest ARRIVAL_SECONDS=5  # harder
make loadtest WORKERS=20 MAX_CONNECTIONS=100   # without the load test tuning
make loadtest PAY=1 TOKEN=tok_ok THINK_SECONDS=30   # runners who get a spot also pay (AT-1)
make crashtest                   # kill the app and the workers during a rush (AT-5)
make abandontest                 # some holders never pay; others take their spots (AT-3)
```

It switches the stack to the load test config (`compose.loadtest.yaml`), uses its
own database `app_loadtest`, and switches back afterwards, also after a failure.
The app is unavailable as a development server meanwhile. It exits with an error
if a k6 threshold, the counter check, the payments check or one of the samplers fails, or
if PostgreSQL refused a connection attempt.

Each run also gets its own payment stand-in and email catcher, new and empty, and
removes them afterwards. The development ones, and their data, are not touched.

`WORKERS` (default 60) sets the PHP-FPM workers for everything but payments, and
`MAX_CONNECTIONS` (default 200) PostgreSQL's limit. Payments have 30 workers of their own,
in every stack. The script checks what is really running.

## Paying

With `PAY=1`, a runner who gets a spot waits a random time of up to `THINK_SECONDS`
(default 30), as if filling in the form, and then pays. `TOKEN` picks how the payment
stand-in behaves: `tok_ok` (the default) answers at once and `tok_slow` after 2 seconds.
The others are listed in `stand-ins/payments/index.php`. Several tokens separated by
commas are used equally often.

k6 sees only the payments that are answered at once. So after the rush the script waits,
for up to 5 minutes, until nothing is pending. The run then fails unless every spot has a
confirmed registration, and the stand-in has as many charges as there are `paid`
payments. With `THINK_SECONDS` of 30 or more, the run also fails if any payment request
takes 10 seconds or longer (NFR-17). With less, payment times have no threshold.

## The crash test

`make crashtest` runs a rush in which a third of the payments are answered at once, a
third after 2 seconds, and a third are charged but answered with an error (`tok_lost`).
Ten seconds in, it kills the app and both workers with SIGKILL and starts them again. Then
it restarts nginx, which looks up the app's address only when it starts. Whether the site
would recover without that is not tested. It
uses the normal stack's 20 workers, 30 payment workers and 100 connections. Requests that
fail while the app is down are expected. It passes when, within 5 minutes of the rush ending:

- no payment, refund or email is pending
- the counter check and the payments check find nothing
- the stand-in has as many charges as there are `paid` payments, and as many refunds as
  there are `sent` refunds
- no distance is over capacity

It also fails if no payment was pending at the crash, or if no new payment was saved after
the restart, because such a run proves nothing.

## The abandoned checkouts test

`make abandontest` lets 500 runners take all 500 spots, of whom 300 pay and 200 walk
away. 500 other runners then ask for a spot every 1 to 2 seconds. A hold lasts 10
minutes, so the script moves the expiry of the 200 abandoned holds to 30 seconds ahead
in the database. The worker still has to expire them itself. It passes when exactly 200
of the waiting runners get a spot, none before the holds expired and none more than 30
seconds after (NFR-7), and the counter and payments checks find nothing. It writes to
`loadtest/out/<time>-abandon/`.

## Raw output

Each run writes to `loadtest/out/<time>-runners<N>-seconds<S>-workers<W>/`, which git
ignores. With `PAY=1` the token and the thinking time are added to the name.

| File | Contents |
| --- | --- |
| `k6.txt` | Thresholds and latencies |
| `summary.txt` | Workers of both pools, `max_connections`, peak connections, refused connection attempts, peak lock waits, connections opened, errors |
| `lock-waits.txt` | Five times a second: time, lock waits, connections, idle in transaction, wait events |
| `resources.txt` | Five times a second: CPU time and memory of each container, from its cgroup files, and of the machine |
| `resources-summary.txt` | Peak and average CPU during the rush, peak memory, swap, k6's iterations and virtual users |
| `top-queries.txt` | Top 5 of `pg_stat_statements` for the rush: calls, total ms, mean ms, query |
| `db.log` | What PostgreSQL logged since the rush began, where refused connection attempts are counted |
| `status-codes.txt`, `nginx.log`, `app.log` | What was answered and logged |
| `payments.txt` | With `PAY=1`: confirmed registrations, charges, and the longest wait for a payment and for an email |
| `workers.log` | What both workers logged |
| `prepare.txt`, `settings.txt`, `counter-check.txt`, `payments-check.txt` | Row counts before the rush, verified settings, both checks |

The crash test writes to `loadtest/out/<time>-crash/`: `crash.txt` has what was pending at
the crash, and `rows.txt` the counts at the end.

## Recording a run

Add a file here named `YYYY-MM-DD-<what changed>.md`. Change one thing at a time
and compare with the previous file. Every entry records the PHP worker counts,
`max_connections` and the peak number of connections seen. Results describe the
computer they ran on; they are not a claim about production capacity.

Peak connections and lock waits come from five samples a second, so real peaks can
still be higher. Files from before 2027-01-02 took one a second.

"Refused connection attempts" counts the lines in PostgreSQL's log that report one. One refusal
can log more than one line, so read it as a sign and not as a number of requests. Any number
above 0 fails the run.

CPU and memory come from `sample.sh`, in a container of its own that reads every
container's cgroup files. CPU time is a counter, so none is missed; the peak is the
highest average over any second, and shorter spikes are flattened. Sampled memory
is `memory.current` minus inactive file cache (what `docker stats` shows) and can
miss a spike shorter than 0.2 s. The kernel's high-water mark (`memory.peak`) misses
nothing, but includes file cache and covers the container's whole life: for `app`
and `db` that includes preparing the data.
