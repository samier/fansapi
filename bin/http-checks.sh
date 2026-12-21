#!/usr/bin/env bash
# Checks that Http::fake cannot cover: a real 50 MB response, a real timeout and the provider adapter over a socket.
# The provider response is tests/Fixtures/onlyfansapi-profile.json. It is made-up data, not the real profile.
. "$(dirname "$0")/lib.sh"
start_all
export REFRESH_MAX_CALLS=1
echo "== 50 MB response, 512 KB limit";      php artisan profile:fetch huge || true
echo "== same response with the limit off";  UPSTREAM_MAX_BODY_BYTES=200000000 php -d memory_limit=1G artisan profile:fetch huge | grep Peak || true
echo "== response slower than the 2s timeout"; time php artisan profile:fetch slow || true
echo "== a 500 whose body is cut off"; php artisan profile:fetch cutoff || true
echo "lines in any log that quote the upstream body: $(cat storage/logs/*.log 2>/dev/null | grep -c upstream-body-fragment || true)"
echo "== provider adapter, documented shape, fixture data"
UPSTREAM_DRIVER=onlyfansapi UPSTREAM_URL=http://127.0.0.1:8099/api UPSTREAM_API_KEY=stub php artisan profile:fetch onlyfans.com/madison420ivy
echo "== provider adapter, unknown profile"
UPSTREAM_DRIVER=onlyfansapi UPSTREAM_URL=http://127.0.0.1:8099/api UPSTREAM_API_KEY=stub php artisan profile:fetch nobody || true
