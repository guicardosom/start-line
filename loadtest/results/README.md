# Load test results

## Running it

```
make up                          # once
make loadtest                    # 5,000 runners in 60 s for 500 spots
make loadtest RUNNERS=200 SPOTS=20 ARRIVAL_SECONDS=5
make loadtest ARRIVAL_SECONDS=5  # harder
```

It switches the stack to the load test config (`compose.loadtest.yaml`), uses its
own database `app_loadtest`, and switches back afterwards, also after a failure.
The app is unavailable as a development server meanwhile. It exits with an error
if a k6 threshold, the counter check or the database sampler fails.

## Raw output

Each run writes to `loadtest/out/<time>-runners<N>-seconds<S>/`, which git ignores:

| File | Contents |
| --- | --- |
| `k6.txt` | Thresholds and latencies |
| `summary.txt` | Workers, `max_connections`, peak connections and lock waits, connections opened, errors |
| `lock-waits.txt` | Once a second: time, lock waits, connections, idle in transaction, wait events |
| `cpu.txt` | About every 2 s: CPU of the machine and of each container (100% = one logical CPU) |
| `top-queries.txt` | Top 5 of `pg_stat_statements` for the rush: calls, total ms, mean ms, query |
| `status-codes.txt`, `nginx.log`, `app.log` | What was answered and logged |
| `prepare.txt`, `settings.txt`, `counter-check.txt` | Row counts before the rush, verified settings, counter check |

## Recording a run

Add a file here named `YYYY-MM-DD-<what changed>.md`. Change one thing at a time
and compare with the previous file. Every entry records the PHP worker count,
`max_connections` and the peak number of connections seen. Results describe the
computer they ran on; they are not a claim about production capacity.

Peaks come from one sample a second, so real peaks can be higher.
