#!/usr/bin/env bash
# Replays the incident before and after the fix on real Redis and Horizon. Takes about a minute.
. "$(dirname "$0")/lib.sh"
start_all
[ $# -gt 0 ] || set -- broken fixed
for handler in "$@"; do
    php artisan workload:run "$handler"
    echo "worker memory after the $handler run (KB):"; ps -eo pid,rss,args | grep "[h]orizon:work redis" | cut -c1-60
done
