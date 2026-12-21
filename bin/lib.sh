# Shared by the drills. Starts a private Redis (port 6390), the stub upstream (8099) and Horizon.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
export APP_ENV=workload STUB_DIR="${TMPDIR:-/tmp}/profile-stub"
export DB_DATABASE="$PWD/storage/app/workload.sqlite"
RUN=storage/logs
pids=()

# Stop in reverse order: Horizon needs Redis to shut down cleanly, so it goes first and Redis goes last.
cleanup() {
    local i n
    for ((i = ${#pids[@]} - 1; i >= 0; i--)); do
        kill "${pids[i]}" 2>/dev/null || continue
        for n in $(seq 150); do kill -0 "${pids[i]}" 2>/dev/null || break; sleep 0.1; done
        kill -9 "${pids[i]}" 2>/dev/null || true
    done
}
trap cleanup EXIT

wait_for() { # wait_for <what> <command...>
    local what=$1; shift
    for _ in $(seq 100); do "$@" >/dev/null 2>&1 && return 0; sleep 0.1; done
    echo "$what did not start" >&2; exit 1
}

start_all() {
    if (exec 3<>/dev/tcp/127.0.0.1/6390) 2>/dev/null || (exec 3<>/dev/tcp/127.0.0.1/8099) 2>/dev/null; then
        echo "Port 6390 or 8099 is already in use" >&2; exit 1
    fi
    redis-server --port 6390 --bind 127.0.0.1 --save '' --appendonly no --daemonize no >"$RUN/redis.out" 2>&1 & pids+=($!)
    PHP_CLI_SERVER_WORKERS=12 php -S 127.0.0.1:8099 stub/upstream.php >"$RUN/stub.out" 2>&1 & pids+=($!)
    wait_for Redis redis-cli -p 6390 ping
    wait_for Stub curl -fs 'http://127.0.0.1:8099/_reset'
    # Always a new database file: a run that was killed must not leave anything behind for the next one.
    rm -f "$DB_DATABASE" "$DB_DATABASE-wal" "$DB_DATABASE-shm"
    touch "$DB_DATABASE"; php artisan migrate --force -q
    php artisan horizon >"$RUN/horizon.out" 2>&1 & pids+=($!)
    wait_for Horizon sh -c 'php artisan horizon:status | grep -q running'
    # Horizon reports "running" before its workers exist; wait for all three.
    wait_for Workers sh -c '[ "$(pgrep -fc "horizon:work redis.*--queue=refresh")" -ge 3 ]'
}
