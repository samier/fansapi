#!/usr/bin/env bash
# Really kills a Horizon worker (SIGKILL) after its database commit and before the queue acknowledgement,
# then waits for Redis to redeliver the job.
export INCIDENT_CRASH_AFTER_WRITE=crash01
. "$(dirname "$0")/lib.sh"
rm -f storage/logs/workload.log
start_all
redis() { redis-cli -p 6390 --raw keys "*$1" | head -1; }
row() { php -r '$d=new PDO("sqlite:".getenv("DB_DATABASE")); foreach($d->query("select username,likes,revision,last_attempt_outcome,last_failure_kind,refresh_calls,last_success_at from profiles where username=".$d->quote($argv[1]),PDO::FETCH_ASSOC) as $r) echo json_encode($r),"\n";' "$1"; }

echo "== worker processes before";  pgrep -f 'horizon:work redis.*--queue=refresh' | tr '\n' ' '; echo
php artisan profile:fetch crash01 --queue
sleep 3
echo "== 3s later: data is committed, but the job is still reserved (never acknowledged)"
row crash01
echo "reserved jobs: $(redis-cli -p 6390 zcard "$(redis queues:refresh:reserved)")"
echo "== worker processes after the kill (Horizon replaced one)"; pgrep -f 'horizon:work redis.*--queue=refresh' | tr '\n' ' '; echo
echo "== waiting for retry_after (12s) to pass"
sleep 12
row crash01
key=$(redis queues:refresh:reserved); echo "reserved jobs: $([ -z "$key" ] && echo 0 || redis-cli -p 6390 zcard "$key")"
echo "== upstream saw this many requests for crash01"; curl -s http://127.0.0.1:8099/_requests | grep -c crash01
echo "== log"; grep crash01 storage/logs/workload.log; grep superseded storage/logs/workload.log
