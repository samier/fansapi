#!/usr/bin/env bash
# Soak test: many refreshes through real Redis and Horizon, sampling the memory of every worker every 2 seconds.
# Usage: bash bin/soak.sh [jobs=5000] [accounts=10]     Takes a few minutes.
. "$(dirname "$0")/lib.sh"
rm -f storage/logs/workload.log
start_all
php bin/soak.php "${1:-5000}" "${2:-10}"
