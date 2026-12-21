#!/usr/bin/env bash
# Starts the local backing services for development: a project-only MySQL 8 (docker, port 3308) and MailHog (SMTP 1025, UI 8025).
# Idempotent: safe to run repeatedly.  Usage: scripts/dev-services.sh [start|stop|status]
set -euo pipefail
cmd="${1:-start}"
MAILHOG_BIN="${MAILHOG_BIN:-$HOME/.local/bin/mailhog}"

start() {
  if docker ps -a --format '{{.Names}}' | grep -qx prms-mysql; then
    docker start prms-mysql >/dev/null
  else
    docker run -d --name prms-mysql --restart unless-stopped -p 127.0.0.1:3308:3306 \
      -e MYSQL_ROOT_PASSWORD=prms_root_dev -e MYSQL_DATABASE=prms -e MYSQL_USER=prms -e MYSQL_PASSWORD=prms_dev_pass \
      -v prms-mysql-data:/var/lib/mysql mysql:8.0 >/dev/null
  fi
  echo -n "Waiting for MySQL"; until docker exec prms-mysql mysqladmin ping -uroot -pprms_root_dev --silent 2>/dev/null; do echo -n .; sleep 2; done; echo " ready"
  docker exec prms-mysql mysql -uroot -pprms_root_dev -e "create database if not exists prms_test; grant all on prms_test.* to 'prms'@'%'; flush privileges;" 2>/dev/null
  if ! (ss -ltn | grep -q ':8025 '); then
    if [ -x "$MAILHOG_BIN" ]; then nohup "$MAILHOG_BIN" >"${TMPDIR:-/tmp}/mailhog.log" 2>&1 & echo "MailHog started (UI http://localhost:8025)";
    else echo "MailHog binary not found at $MAILHOG_BIN — see README (or: docker run -d --name prms-mailhog -p 1025:1025 -p 8025:8025 mailhog/mailhog)"; fi
  else echo "MailHog already running (UI http://localhost:8025)"; fi
}
stop() { docker stop prms-mysql >/dev/null 2>&1 || true; pkill -x mailhog 2>/dev/null || true; echo stopped; }
status() { docker ps --filter name=prms-mysql --format 'mysql: {{.Status}}'; ss -ltn | grep -q ':8025 ' && echo "mailhog: listening on 8025" || echo "mailhog: not running"; }
case "$cmd" in start) start;; stop) stop;; status) status;; *) echo "usage: $0 [start|stop|status]"; exit 1;; esac
