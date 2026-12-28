#!/usr/bin/env bash
# Runs inside its own container, which sees every container's cgroup (run.sh
# starts it). Five times a second it prints the counters the kernel keeps:
#   S time busy-ticks total-ticks swap-used-kB available-kB pages-swapped-out
#   C time name cpu-microseconds memory-bytes inactive-file-bytes anon-bytes peak-bytes
# Arguments: name=container-id for the containers that are already running.
# A container that appears after this one started is reported as "k6".
set -u
root=/sys/fs/cgroup/docker

declare -A name known
for pair in "$@"; do name[${pair#*=}]=${pair%%=*}; done
# Without these directories every figure would silently be zero. They exist only
# with Docker's cgroupfs driver (the systemd driver lays them out differently).
missing() {
  echo "sample.sh: $1 not found. It needs Docker's cgroupfs driver on cgroup v2." >&2
  exit 1
}
[ -d "$root" ] || missing "$root"
for id in "${!name[@]}"; do
  [ -f "$root/$id/cpu.stat" ] || missing "the cgroup of ${name[$id]} ($root/$id)"
done
for dir in "$root"/*/; do
  id=$(basename "$dir")
  known[$id]=yes
done
# This container, so that the cost of sampling is visible too.
self=$(sed 's#.*/##' /proc/self/cgroup)
name[$self]=sampler

while true; do
  now=$EPOCHREALTIME
  read -r _ user nice system idle iowait irq softirq steal _ < /proc/stat
  while read -r key value _; do
    case $key in
      MemAvailable:) available=$value ;;
      SwapTotal:) swap_total=$value ;;
      SwapFree:) swap_free=$value ;;
    esac
  done < /proc/meminfo
  while read -r key value; do
    if [ "$key" = pswpout ]; then swapped=$value; fi
  done < /proc/vmstat
  busy=$((user + nice + system + irq + softirq + steal))
  echo "S $now $busy $((busy + idle + iowait)) $((swap_total - swap_free)) $available $swapped"

  for dir in "$root"/*/; do
    dir=${dir%/}
    id=${dir##*/}
    label=${name[$id]:-}
    if [ -z "$label" ]; then
      if [ -n "${known[$id]:-}" ]; then continue; fi
      label=k6
    fi
    # A container can disappear between two reads; skip that sample.
    {
      read -r _ usage < "$dir/cpu.stat" &&
        read -r current < "$dir/memory.current" &&
        read -r peak < "$dir/memory.peak" || continue
      inactive=0 anon=0
      while read -r key value; do
        case $key in
          inactive_file) inactive=$value ;;
          anon) anon=$value ;;
        esac
      done < "$dir/memory.stat"
    } 2> /dev/null
    echo "C $now $label $usage $current $inactive $anon $peak"
  done
  sleep 0.2
done
