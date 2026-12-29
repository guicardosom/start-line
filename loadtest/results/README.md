# Load test results

## Running it

```
make up                          # once
make loadtest                    # 5,000 runners in 60 s for 500 spots
make loadtest RUNNERS=200 SPOTS=20 ARRIVAL_SECONDS=5
make loadtest ARRIVAL_SECONDS=5  # harder
make loadtest WORKERS=20 MAX_CONNECTIONS=100   # without the load test tuning
```

It switches the stack to the load test config (`compose.loadtest.yaml`), uses its
own database `app_loadtest`, and switches back afterwards, also after a failure.
The app is unavailable as a development server meanwhile. It exits with an error
if a k6 threshold, the counter check or one of the samplers fails.

`WORKERS` (default 60) and `MAX_CONNECTIONS` (default 150) set PHP-FPM workers and
PostgreSQL's limit; the script checks what is really running.

## Raw output

Each run writes to `loadtest/out/<time>-runners<N>-seconds<S>-workers<W>/`, which git ignores:

| File | Contents |
| --- | --- |
| `k6.txt` | Thresholds and latencies |
| `summary.txt` | Workers, `max_connections`, peak connections and lock waits, connections opened, errors |
| `lock-waits.txt` | Once a second: time, lock waits, connections, idle in transaction, wait events |
| `resources.txt` | Five times a second: CPU time and memory of each container, from its cgroup files, and of the machine |
| `resources-summary.txt` | Peak and average CPU during the rush, peak memory, swap, k6's iterations and virtual users |
| `top-queries.txt` | Top 5 of `pg_stat_statements` for the rush: calls, total ms, mean ms, query |
| `status-codes.txt`, `nginx.log`, `app.log` | What was answered and logged |
| `prepare.txt`, `settings.txt`, `counter-check.txt` | Row counts before the rush, verified settings, counter check |

## Recording a run

Add a file here named `YYYY-MM-DD-<what changed>.md`. Change one thing at a time
and compare with the previous file. Every entry records the PHP worker count,
`max_connections` and the peak number of connections seen. Results describe the
computer they ran on; they are not a claim about production capacity.

Peak connections and lock waits come from one sample a second, so real peaks can
be higher.

CPU and memory come from `sample.sh`, in a container of its own that reads every
container's cgroup files. CPU time is a counter, so none is missed; the peak is the
highest average over any second, and shorter spikes are flattened. Sampled memory
is `memory.current` minus inactive file cache (what `docker stats` shows) and can
miss a spike shorter than 0.2 s. The kernel's high-water mark (`memory.peak`) misses
nothing, but includes file cache and covers the container's whole life: for `app`
and `db` that includes preparing the data.
