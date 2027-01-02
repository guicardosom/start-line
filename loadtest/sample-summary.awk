# Summarizes the output of sample.sh. Set "start" and "end" (epoch seconds) to
# the rush. Memory peaks cover every sample; CPU covers the rush only.
# CPU: 100% = one logical CPU for containers, 100% = all CPUs for the machine.

# Adds one reading of a counter that only grows.
function add(who, time, value, scale,    n) {
    n = ++count[who]
    at[who, n] = time
    total[who, n] = value
    factor[who] = scale
}

$1 == "S" {
    add("machine", $2, $3, 0)
    ticks[count["machine"]] = $4
    if ($5 > swap) swap = $5
    if (!available || $6 < available) available = $6
    if (!seen_swap) { first_swapped = $7; seen_swap = 1 }
    last_swapped = $7
    if (previous) { gap = $2 - previous; if (gap > longest) longest = gap }
    previous = $2
}

$1 == "C" {
    add($3, $2, $4, 1)
    used = $5 - $6
    if (used > memory[$3]) memory[$3] = used
    if ($7 > anon[$3]) anon[$3] = $7
    if ($8 > high[$3]) high[$3] = $8
}

# Percent between two samples of one counter.
function percent(who, i, j) {
    if (who == "machine") return 100 * (total[who, j] - total[who, i]) / (ticks[j] - ticks[i])
    return 100 * (total[who, j] - total[who, i]) / 1000000 / (at[who, j] - at[who, i])
}

END {
    printf "samples: %d, longest gap between two: %.2f s\n", count["machine"], longest
    n = split("machine k6 app db nginx worker worker-external payments-loadtest mail-loadtest sampler", order, " ")
    for (o = 1; o <= n; o++) {
        who = order[o]
        peak = 0; first = 0; last = 0; i = 1
        for (j = 1; j <= count[who]; j++) {
            if (at[who, j] < start || at[who, j] > end) continue
            if (!first) { first = j; i = j }
            last = j
            # The shortest window of at least one second that ends here.
            while (i + 1 < j && at[who, j] - at[who, i + 1] >= 1) i++
            if (at[who, j] - at[who, i] >= 1 && percent(who, i, j) > peak) peak = percent(who, i, j)
        }
        average = (last > first) ? percent(who, first, last) : 0
        printf "%s cpu during the rush: peak over 1 s %.0f%%, average %.0f%%\n", who, peak, average
        if (who != "machine")
            printf "%s memory: peak sampled %.0f MiB (anon %.0f MiB), kernel high-water mark %.0f MiB\n", \
                who, memory[who] / 1048576, anon[who] / 1048576, high[who] / 1048576
    }
    printf "machine: lowest available memory %.0f MiB, peak swap used %.0f MiB, pages swapped out %d\n", \
        available / 1024, swap / 1024, last_swapped - first_swapped
}
