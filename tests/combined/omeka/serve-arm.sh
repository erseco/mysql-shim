#!/bin/sh
# Serve one built arm on its own loopback port and write the server's pid.
#
# Usage: serve-arm.sh start|stop <arm directory> <port>
#
# The host's Playwright config reuses whatever answers on its default port, so
# every arm is served here on a port of its own and the tests are always run
# with PLAYWRIGHT_EXTERNAL_SERVER=1 and PLAYWRIGHT_BASE_URL.
set -eu
ACTION=${1:?start or stop}
ARM=$(cd "${2:?arm directory}" && pwd)
PORT=${3:?port}
PID_FILE="$ARM.server-$PORT.pid"

case "$ACTION" in
  start)
    if curl -fsS -o /dev/null "http://127.0.0.1:$PORT/playground.config.json" 2>/dev/null; then
      echo "serve-arm: something already answers on port $PORT" >&2
      exit 1
    fi
    (cd "$ARM" && PORT=$PORT nohup node ./scripts/dev-server.mjs >"$ARM.server-$PORT.log" 2>&1 & echo $! >"$PID_FILE")
    for _ in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
      if curl -fsS -o /dev/null "http://127.0.0.1:$PORT/assets/manifests/latest.json" 2>/dev/null; then
        echo "serving $ARM on http://127.0.0.1:$PORT (pid $(cat "$PID_FILE"))"
        exit 0
      fi
      sleep 0.5
    done
    echo "serve-arm: the server did not answer on port $PORT" >&2
    exit 1
    ;;
  stop)
    # Only the dev server of this arm: the listener on the port must be a
    # node process whose working directory is the arm.
    for pid in $(lsof -nP -tiTCP:"$PORT" -sTCP:LISTEN 2>/dev/null || true); do
      cwd=$(lsof -a -p "$pid" -d cwd -Fn 2>/dev/null | sed -n 's/^n//p')
      if [ "$cwd" = "$ARM" ]; then
        kill "$pid" 2>/dev/null || true
      else
        echo "serve-arm: pid $pid on port $PORT is not this arm's server; left alone" >&2
      fi
    done
    rm -f "$PID_FILE"
    ;;
  *)
    echo "serve-arm: unknown action $ACTION" >&2
    exit 2
    ;;
esac
