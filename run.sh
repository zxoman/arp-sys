#!/usr/bin/env bash
#
# Local dev stack in one command: MariaDB (project socket) → Laravel API → Vite front.
#
#   ./run.sh            # start everything (skips the parts that are already up)
#   ./run.sh stop       # stop API, front and the local MariaDB
#   ./run.sh restart    # stop, then start
#   ./run.sh status     # what is up and on which port
#
# Ports: API_PORT=8000, WEB_PORT=8443 (override: `API_PORT=8001 ./run.sh`).
# The local database lives in /tmp/opencode (a tmp directory, wiped on reboot); on a fresh
# database the script runs `migrate --seed` once, which creates the first admin (admin / password123).
# Nothing in this repo or on the live server is touched.
#
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BACKEND="$ROOT/backend"
FRONT="$ROOT/front"

PHP_BIN="${PHP_BIN:-/opt/lampp/bin/php}"
MYSQL_BIN="${MYSQL_BIN:-/opt/lampp/bin/mysql}"
MYSQLADMIN_BIN="${MYSQLADMIN_BIN:-/opt/lampp/bin/mysqladmin}"
MYSQL_INSTALL_DB="${MYSQL_INSTALL_DB:-/opt/lampp/bin/mysql_install_db}"
MARIADBD_BIN="${MARIADBD_BIN:-/opt/lampp/sbin/mariadbd}"

API_PORT="${API_PORT:-8000}"
WEB_PORT="${WEB_PORT:-8443}"
DB_PORT="${DB_PORT:-3307}"
DB_NAME="${DB_NAME:-arp_sys}"
DB_TEST_NAME="${DB_TEST_NAME:-arp_sys_test}"

RUN_DIR="${ARP_RUN_DIR:-/tmp/opencode}"
DB_DIR="$RUN_DIR/mysql-data"
DB_RUN="$RUN_DIR/mysql-run"
DB_SOCKET="$DB_RUN/mysqld.sock"
DB_CNF="$RUN_DIR/my.cnf"
DB_PID="$DB_RUN/mysqld.pid"
DB_LOG="$RUN_DIR/mariadb.log"
API_PID="$RUN_DIR/api.pid"
API_LOG="$RUN_DIR/api.log"
WEB_PID="$RUN_DIR/front.pid"
WEB_LOG="$RUN_DIR/front.log"

step() { printf '\n\033[1;36m▸ %s\033[0m\n' "$*"; }
note() { printf '  %s\n' "$*"; }
warn() { printf '\033[1;33m! %s\033[0m\n' "$*" >&2; }
die() { printf '\033[1;31m✗ %s\033[0m\n' "$*" >&2; exit 1; }

usage() {
  sed -n '3,13p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
  exit 0
}

port_open() { (exec 3<>"/dev/tcp/127.0.0.1/$1") 2>/dev/null; }
pid_alive() { [ -n "${1:-}" ] && kill -0 "$1" 2>/dev/null; }

db_up() { "$MYSQL_BIN" --socket="$DB_SOCKET" -uroot -e 'SELECT 1' >/dev/null 2>&1; }

# Wait until `check` succeeds (a command), then fail with the last lines of the log.
wait_for() {
  local tries="$1" log="$2" what="$3"
  shift 3
  for _ in $(seq 1 "$tries"); do
    if "$@"; then return 0; fi
    sleep 0.5
  done
  if [ -f "$log" ]; then tail -n 20 "$log" >&2; fi
  die "$what failed to start — see $log"
}

# ── database ──────────────────────────────────────────────────────────────────
start_db() {
  mkdir -p "$DB_DIR" "$DB_RUN"

  if db_up; then
    note "database already running ($DB_SOCKET)"
    return 1
  fi

  cat >"$DB_CNF" <<CNF
[mysqld]
datadir=$DB_DIR
socket=$DB_SOCKET
port=$DB_PORT
pid-file=$DB_PID
bind-address=127.0.0.1
character-set-server=utf8mb4
collation-server=utf8mb4_unicode_ci
CNF

  if [ ! -d "$DB_DIR/mysql" ]; then
    note "initialising a fresh database in $DB_DIR"
    "$MYSQL_INSTALL_DB" --defaults-file="$DB_CNF" --datadir="$DB_DIR" \
      --auth-root-authentication-method=normal >/dev/null 2>&1 || die "mysql_install_db failed"
  fi

  rm -f "$DB_SOCKET" "$DB_PID"
  setsid nohup "$MARIADBD_BIN" --defaults-file="$DB_CNF" >>"$DB_LOG" 2>&1 </dev/null &
  wait_for 60 "$DB_LOG" "MariaDB" db_up

  "$MYSQL_BIN" --socket="$DB_SOCKET" -uroot -e \
    "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\
     CREATE DATABASE IF NOT EXISTS \`$DB_TEST_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

  # Fresh = the app database had no user tables before we created it.
  if ! "$MYSQL_BIN" --socket="$DB_SOCKET" -uroot -N -e "SHOW TABLES FROM \`$DB_NAME\`" | grep -q .; then
    return 0
  fi
  return 1
}

stop_db() {
  if db_up; then
    "$MYSQLADMIN_BIN" --socket="$DB_SOCKET" -uroot shutdown >/dev/null 2>&1 || true
    for _ in $(seq 1 40); do db_up || break; sleep 0.25; done
  fi
  if [ -f "$DB_PID" ]; then
    local pid
    pid="$(cat "$DB_PID" 2>/dev/null || true)"
    if pid_alive "$pid"; then
      kill -TERM "$pid" 2>/dev/null || true
      sleep 1
      kill -KILL "$pid" 2>/dev/null || true
    fi
  fi
  if db_up; then warn "database is still answering on $DB_SOCKET"; else note "database stopped"; fi
}

# ── backend ───────────────────────────────────────────────────────────────────
ensure_env() {
  [ -f "$BACKEND/.env" ] && return 0
  note "creating backend/.env from .env.example"
  cp "$BACKEND/.env.example" "$BACKEND/.env"
  sed -i \
    -e 's/^DB_CONNECTION=.*/DB_CONNECTION=mysql/' \
    -e 's/^# *DB_DATABASE=.*/DB_DATABASE=arp_sys/' \
    -e 's/^# *DB_USERNAME=.*/DB_USERNAME=root/' \
    -e 's/^# *DB_PASSWORD=.*/DB_PASSWORD=/' \
    "$BACKEND/.env"
  echo "DB_SOCKET=$DB_SOCKET" >>"$BACKEND/.env"
  (cd "$BACKEND" && "$PHP_BIN" artisan key:generate --force >/dev/null)
}

start_api() {
  if [ -f "$API_PID" ] && pid_alive "$(cat "$API_PID" 2>/dev/null || true)"; then
    note "API already running (pid $(cat "$API_PID"))"
    return 0
  fi
  if port_open "$API_PORT"; then
    warn "port $API_PORT is taken by another process (not this script)."
    die "stop that process or pick another port: API_PORT=8001 ./run.sh"
  fi
  [ -d "$BACKEND/vendor" ] || die "backend/vendor is missing — run 'composer install' in backend/ first"
  ensure_env

  (
    cd "$BACKEND"
    PORT="$API_PORT" setsid nohup ./scripts/serve.sh >>"$API_LOG" 2>&1 </dev/null &
    echo $! >"$API_PID"
  )
  wait_for 60 "$API_LOG" "API" port_open "$API_PORT"
  note "API on http://127.0.0.1:$API_PORT (pid $(cat "$API_PID"))"
}

# ── front ─────────────────────────────────────────────────────────────────────
start_web() {
  if [ -f "$WEB_PID" ] && pid_alive "$(cat "$WEB_PID" 2>/dev/null || true)"; then
    note "front already running (pid $(cat "$WEB_PID"))"
    return 0
  fi
  if port_open "$WEB_PORT"; then
    warn "port $WEB_PORT is taken by another process (not this script)."
    die "stop that process or pick another port: WEB_PORT=8444 ./run.sh"
  fi
  [ -d "$FRONT/node_modules" ] || die "front/node_modules is missing — run 'npm install' in front/ first"

  (
    cd "$FRONT"
    PORT="$WEB_PORT" VITE_API_PROXY="http://127.0.0.1:$API_PORT" \
      setsid nohup npm run dev >>"$WEB_LOG" 2>&1 </dev/null &
    echo $! >"$WEB_PID"
  )
  wait_for 120 "$WEB_LOG" "front" port_open "$WEB_PORT"
  note "front on http://127.0.0.1:$WEB_PORT (pid $(cat "$WEB_PID"))"
}

# ── shared stop ───────────────────────────────────────────────────────────────
stop_one() {
  local file="$1" name="$2" pid
  [ -f "$file" ] || return 0
  pid="$(cat "$file" 2>/dev/null || true)"
  if pid_alive "$pid"; then
    kill -TERM -- "-$pid" 2>/dev/null || kill -TERM "$pid" 2>/dev/null || true
    for _ in $(seq 1 20); do pid_alive "$pid" || break; sleep 0.25; done
    kill -KILL -- "-$pid" 2>/dev/null || true
    note "$name stopped"
  fi
  rm -f "$file"
}

# ── commands ──────────────────────────────────────────────────────────────────
cmd_start() {
  mkdir -p "$RUN_DIR"
  local fresh=0

  step "Database"
  if start_db; then fresh=1; fi

  step "Migrations"
  ensure_env
  if [ "$fresh" = 1 ]; then
    (cd "$BACKEND" && "$PHP_BIN" artisan migrate --seed --force >/dev/null) || die "migrate --seed failed"
    note "fresh database: migrated and seeded"
  else
    (cd "$BACKEND" && "$PHP_BIN" artisan migrate --force >/dev/null) || die "migrate failed"
    note "migrations up to date"
  fi

  step "API"
  start_api

  step "Front"
  start_web

  printf '\n\033[1;32m✓ المشروع شغّال\033[0m\n'
  printf '  الواجهة:  http://127.0.0.1:%s\n' "$WEB_PORT"
  printf '  الـAPI:   http://127.0.0.1:%s/api/v1\n' "$API_PORT"
  if [ "$fresh" = 1 ]; then
    printf '  الدخول:   admin / password123\n'
  fi
  printf '  السجلات:  %s · %s · %s\n' "$API_LOG" "$WEB_LOG" "$DB_LOG"
  printf '  إيقاف:    ./run.sh stop\n\n'
}

cmd_stop() {
  step "Stopping"
  stop_one "$WEB_PID" "front"
  stop_one "$API_PID" "API"
  stop_db
}

cmd_status() {
  if db_up; then note "database  up    socket $DB_SOCKET"; else note "database  down"; fi
  if port_open "$API_PORT"; then note "API       up    http://127.0.0.1:$API_PORT"; else note "API       down"; fi
  if port_open "$WEB_PORT"; then note "front     up    http://127.0.0.1:$WEB_PORT"; else note "front     down"; fi
}

case "${1:-start}" in
  start) cmd_start ;;
  stop) cmd_stop ;;
  restart)
    cmd_stop
    cmd_start
    ;;
  status) cmd_status ;;
  -h | --help) usage ;;
  *) usage ;;
esac
