#!/bin/sh
# The native control site: Omeka S on PHP's built-in server and a real MySQL
# or MariaDB server, to see what the server answers where a bridge arm differs.
#
#   sh setup.sh prepare <work directory> <omeka-s release zip> <db host> <db port> <db user> <db password>
#   sh setup.sh start   <work directory> <port>
#   sh setup.sh stop    <work directory> <port>
#   sh setup.sh remove  <work directory>
#   sh setup.sh config  <omeka directory>     only local.config.php, for a site that a container serves (stack.sh)
#
# PHP is $PHP or "php". The database is always b8_omeka; "remove" drops it and
# deletes the work directory. The server listens on 127.0.0.1 only.
set -eu
HERE=$(cd "$(dirname "$0")" && pwd)
PHP=${PHP:-php}
ACTION=$1
WORK=$2
mkdir -p "$WORK"
WORK=$(cd "$WORK" && pwd)
OMEKA=$WORK/omeka-s

# Omeka's local configuration for a control site, in <directory>/config.
local_config() {
  cat > "$1/config/local.config.php" <<PHPEOF
<?php
// Native control site. Omeka's HTTP client gets a test double for external
// providers: the geocoder's captured answers, and nothing else is reached.
require '$HERE/CapturedHttp.php';
return [
    'logger' => ['log' => false, 'priority' => \\Laminas\\Log\\Logger::NOTICE],
    'http_client' => ['adapter' => \\BridgeObserverNative\\CapturedHttp::class],
    'cli' => ['phpcli_path' => null],
    // No mail leaves a control site.
    'mail' => ['transport' => ['type' => 'inmemory']],
    'thumbnails' => ['types' => ['large' => ['constraint' => 800], 'medium' => ['constraint' => 200], 'square' => ['constraint' => 200]]],
    'translator' => ['locale' => 'en_US'],
    // As in the Playground: thumbnails with GD, jobs run inside the request.
    'service_manager' => ['aliases' => [
        'Omeka\\File\\Store' => 'Omeka\\File\\Store\\Local',
        'Omeka\\File\\Thumbnailer' => 'Omeka\\File\\Thumbnailer\\Gd',
        'Omeka\\Job\\DispatchStrategy' => 'Omeka\\Job\\DispatchStrategy\\Synchronous',
    ]],
    'view_manager' => ['display_exceptions' => true],
    'assets' => ['use_externals' => false],
];
PHPEOF
}

case $ACTION in
config)
  # A site that something else installed and serves (a container image): only the configuration.
  local_config "$2"
  echo "configured $2"
  ;;
prepare)
  [ -d "$OMEKA" ] || unzip -q "$3" -d "$WORK"
  printf 'user = "%s"\npassword = "%s"\ndbname = "b8_omeka"\nhost = "%s"\nport = %s\n' "$6" "$7" "$4" "$5" > "$OMEKA/config/database.ini"
  local_config "$OMEKA"
  mkdir -p "$WORK/observer"
  echo "prepared $OMEKA for b8_omeka on $4:$5"
  ;;
start)
  PORT=$3
  if nc -z 127.0.0.1 "$PORT" 2>/dev/null; then echo "port $PORT is in use" >&2; exit 1; fi
  cd "$OMEKA"
  BRIDGE_OBSERVER_DIR=$WORK/observer nohup "$PHP" -d memory_limit=512M -d upload_max_filesize=64M -d post_max_size=64M -d date.timezone=UTC -d display_errors=0 \
    -S "127.0.0.1:$PORT" -t "$OMEKA" "$HERE/router.php" > "$WORK/server-$PORT.log" 2>&1 &
  echo $! > "$WORK/server-$PORT.pid"
  sleep 1
  echo "serving $OMEKA on http://127.0.0.1:$PORT (pid $(cat "$WORK/server-$PORT.pid"))"
  ;;
stop)
  PORT=$3
  [ -f "$WORK/server-$PORT.pid" ] && kill "$(cat "$WORK/server-$PORT.pid")" 2>/dev/null || true
  rm -f "$WORK/server-$PORT.pid"
  ;;
remove)
  [ -f "$OMEKA/config/database.ini" ] && "$PHP" -r '
    $i = parse_ini_file($argv[1]);
    if ($i["dbname"] !== "b8_omeka") exit(1);
    (new PDO("mysql:host={$i["host"]};port={$i["port"]}", $i["user"], $i["password"], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]))->exec("DROP DATABASE IF EXISTS `b8_omeka`");
    echo "dropped b8_omeka on {$i["host"]}:{$i["port"]}\n";' "$OMEKA/config/database.ini"
  case $WORK in */native/*) rm -rf "$WORK" ;; *) echo "not removing $WORK: not under a native/ directory" >&2 ;; esac
  ;;
*) echo "unknown action $ACTION" >&2; exit 2 ;;
esac
