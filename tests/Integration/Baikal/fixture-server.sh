#!/usr/bin/env bash
# For the official-release fixture on a disposable GitHub Actions runner only.
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${EA_BAIKAL_FIXTURE:-}" == 1 && "${EA_BAIKAL_VERSION:-}" == 0.13.1 ]]
root=$(realpath "${EA_BAIKAL_ROOT:?}")
temp=$(realpath "${RUNNER_TEMP:?}")
[[ "$root" == "$temp/"* && -f "$root/html/dav.php" ]]
pidfile="$temp/ea-baikal-0131.pid"
logfile="$temp/ea-baikal-0131.log"

case "${1:-}" in
  start)
    [[ ! -e "$pidfile" ]]
    (
      cd "$root/html"
      exec nohup php -S 127.0.0.1:8100 -t . >>"$logfile" 2>&1 </dev/null
    ) &
    pid=$!
    echo "$pid" > "$pidfile"
    for i in {1..30}; do
      kill -0 "$pid"
      if curl --silent --max-time 2 --output /dev/null http://127.0.0.1:8100/dav.php/; then exit 0; fi
      sleep 1
    done
    echo "Baikal test server did not start" >&2
    exit 1
    ;;
  stop)
    [[ -e "$pidfile" ]] || exit 0
    pid=$(cat "$pidfile")
    [[ "$pid" =~ ^[0-9]+$ ]]
    if kill -0 "$pid" 2>/dev/null; then
      ps -p "$pid" -o args= | grep -F 'php -S 127.0.0.1:8100 -t .' >/dev/null
      kill "$pid"
    fi
    for i in {1..20}; do
      if ! curl --silent --max-time 1 --output /dev/null http://127.0.0.1:8100/dav.php/; then
        rm -f "$pidfile"
        exit 0
      fi
      sleep 1
    done
    echo "Baikal test server did not stop" >&2
    exit 1
    ;;
  *) exit 2 ;;
esac
