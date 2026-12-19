#!/usr/bin/env bash
set -euo pipefail
d=$(cd "$(dirname "$0")" && pwd)
out="$PWD/runtime-evidence"
mkdir -p "$out"
port=38191; server=''
stop() { if [[ -n "$server" ]]; then kill "$server" 2>/dev/null || :; wait "$server" 2>/dev/null || :; server=''; fi; }
trap stop EXIT
run() {
 local variant="$1" block="$2" n="$3" rate="$4" tree="$CANDIDATE_ROOT" folder="$out/$2/$1"
 stop
 if [[ "$variant" = main ]]; then tree="$BASELINE_ROOT"; fi
 mkdir -p "$folder"
 php "$d/schema.php"
 ORM_CHECKOUT="$tree" LAB_HTTP_PORT="$port" taskset -c "$PHP_CPU" php -d opcache.enable_cli=1 -d opcache.jit=off "$d/swoole.php" >"$folder/server.log" 2>&1 &
 server=$!
 local ready=false
 for _ in {1..90}; do
   if curl --fail --silent --max-time 1 "http://127.0.0.1:$port/" >/dev/null; then ready=true; break; fi
   if ! kill -0 "$server" 2>/dev/null; then break; fi
   sleep 0.15
 done
 if [[ "$ready" != true ]]; then tail -20 "$folder/server.log"; return 2; fi
 if [[ "$block" = idle ]]; then
   php "$d/idle-reconnect.php" "$port" | tee "$folder/idle.json"
   stop
   return
 fi
 taskset -c "$CLIENT_CPU" php "$d/load.php" warmup "$port" 100 160 1000 >"$folder/warmup.json"
 taskset -c "$CLIENT_CPU" php "$d/load.php" "$block" "$port" "$n" "$rate" 100000 >"$folder/result.json"
 php "$d/reconcile.php" "$n" | tee "$folder/reconcile.json"
 local worker; worker=$(jq -r '.summary.pids[0]' "$folder/result.json")
 awk '/^VmRSS:|^VmHWM:/{ print }' "/proc/$worker/status" >"$folder/rss.txt" 2>/dev/null || :
 jq -c .summary "$folder/result.json"
 stop
}
for ((i=0;i<8;i++)); do
  if ((i % 2 == 0)); then variants=(main candidate); else variants=(candidate main); fi
  for variant in "${variants[@]}"; do echo "Block=$i Variant=$variant"; run "$variant" "$i" 320 160; done
done
run candidate soak 10000 400
run candidate idle 0 0
php "$d/schema.php"
php "$d/active-loss.php" swoole "$CANDIDATE_ROOT" | tee "$out/active-fault.json"
