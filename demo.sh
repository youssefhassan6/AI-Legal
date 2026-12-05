#!/usr/bin/env bash
# ============================================================================
# demo.sh — run the whole AI Legal Simulation demo and print a public link.
#
#   ./demo.sh            start everything, reuse the last frontend build
#   ./demo.sh --build    force a fresh frontend build (after code changes)
#
# Starts: the Python agent (:8090, internal only — talked to over localhost
# by Laravel, never exposed), the Laravel dashboard (:8100), the Laravel
# scheduler (drives scheduled emails), and a free Cloudflare quick-tunnel
# for the dashboard. Prints the link to share with the client.
# Press Ctrl+C to stop everything.
#
# The link only works while this script (and this PC) keeps running, and
# the URL changes on every run — send the client the new one each time.
# ============================================================================
set -u
cd "$(dirname "$0")"

ROOT="$(pwd)"
LARAVEL="$ROOT/laravel"
VENV_BIN="$ROOT/venv/bin"
AGENT_RUN_DIR=/tmp/als-run
LOGDIR=/tmp/als-demo-logs
mkdir -p "$LOGDIR"
PIDS=()

say()  { printf '\033[1;36m%s\033[0m\n' "$*"; }
fail() { printf '\033[1;31m%s\033[0m\n' "$*"; cleanup; exit 1; }

cleanup() {
  say "Stopping everything…"
  for pid in "${PIDS[@]:-}"; do kill "$pid" 2>/dev/null; done
  for pid in "${PIDS[@]:-}"; do kill -- -"$pid" 2>/dev/null; done
}
trap 'cleanup; exit 0' INT TERM

# ---- 0. Preflight -----------------------------------------------------------
command -v php >/dev/null || fail "php not found"
command -v node >/dev/null || fail "node not found"
command -v cloudflared >/dev/null || fail "cloudflared not found (install: https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/downloads/)"
[ -x "$VENV_BIN/uvicorn" ] || fail "Python venv not found at $VENV_BIN — create it first (python -m venv venv && venv/bin/pip install -r requirements.txt)"

mkdir -p "$AGENT_RUN_DIR"
[ -L "$AGENT_RUN_DIR/app" ] || ln -s "$ROOT" "$AGENT_RUN_DIR/app"

# ---- 0b. Admin credentials --------------------------------------------------
# The seeder refuses to invent a password, so make sure one exists. Anything we
# generate here is per-run and printed once at the end — never a fixed value
# committed to the repository, which is what this used to do.
ADMIN_EMAIL="$(sed -n 's/^ADMIN_EMAIL=//p' "$LARAVEL/.env" 2>/dev/null | tr -d '"' | head -1)"
ADMIN_EMAIL="${ADMIN_EMAIL:-admin@legal-sim.local}"
EXISTING_PW="$(sed -n 's/^ADMIN_PASSWORD=//p' "$LARAVEL/.env" 2>/dev/null | tr -d '"' | head -1)"

if [ -z "$EXISTING_PW" ]; then
  command -v openssl >/dev/null || fail "openssl not found (needed to generate a demo admin password)"
  DEMO_GENERATED_PW="$(openssl rand -base64 18)"
  export ADMIN_EMAIL ADMIN_PASSWORD="$DEMO_GENERATED_PW"
  say "No ADMIN_PASSWORD in laravel/.env — generating one for this run"
else
  export ADMIN_EMAIL ADMIN_PASSWORD="$EXISTING_PW"
fi

if [ ! -d "$LARAVEL/node_modules" ]; then
  say "Installing frontend dependencies (one-time)…"
  ( cd "$LARAVEL" && npm install ) >"$LOGDIR/npm-install.log" 2>&1 || fail "npm install failed (see $LOGDIR/npm-install.log)"
fi

for port in 8090 8100; do
  if fuser "$port"/tcp >/dev/null 2>&1; then
    say "Port $port is busy — freeing it"
    fuser -k "$port"/tcp >/dev/null 2>&1
    sleep 1
  fi
done

# ---- 1. Python agent ----------------------------------------------------------
say "Starting the AI agent on :8090"
( cd "$AGENT_RUN_DIR" && exec "$VENV_BIN/uvicorn" app.main:app --port 8090 ) >"$LOGDIR/agent.log" 2>&1 &
PIDS+=($!)

# ---- 2. Laravel dashboard + scheduler ------------------------------------------
if [ "${1:-}" = "--build" ] || [ ! -f "$LARAVEL/public/build/manifest.json" ]; then
  say "Building the dashboard frontend…"
  ( cd "$LARAVEL" && npm run build ) >"$LOGDIR/build.log" 2>&1 || fail "Frontend build failed (see $LOGDIR/build.log)"
fi

say "Starting the Laravel dashboard on :8100"
( cd "$LARAVEL" && exec php artisan serve --host=127.0.0.1 --port=8100 ) >"$LOGDIR/laravel.log" 2>&1 &
PIDS+=($!)

say "Starting the scheduler (drives scheduled emails)"
( cd "$LARAVEL" && exec php artisan schedule:work ) >"$LOGDIR/schedule.log" 2>&1 &
PIDS+=($!)

sleep 2

# ---- 3. Tunnel ------------------------------------------------------------------
tunnel() { # $1 = local port, $2 = log name
  cloudflared tunnel --url "http://localhost:$1" --no-autoupdate >"$LOGDIR/$2.log" 2>&1 &
  PIDS+=($!)
}
tunnel_url() { # $1 = log name; waits up to 30s for the URL
  for _ in $(seq 1 30); do
    url=$(grep -o 'https://[a-z0-9-]*\.trycloudflare\.com' "$LOGDIR/$1.log" 2>/dev/null | head -1)
    [ -n "$url" ] && { echo "$url"; return 0; }
    sleep 1
  done
  return 1
}

say "Opening the Cloudflare tunnel…"
tunnel 8100 tunnel-app
APP_URL=$(tunnel_url tunnel-app) || fail "Tunnel did not come up (see $LOGDIR/tunnel-app.log)"

# ---- 4. Smoke test ----------------------------------------------------------------
say "Checking the public link (can take up to a minute)…"
APP_HOST=${APP_URL#https://}
ok="" code=000
for i in $(seq 1 30); do
  ip=$(nslookup -type=A "$APP_HOST" 1.1.1.1 2>/dev/null | awk '/^Address: [0-9.]+$/{print $2; exit}')
  if [ -n "$ip" ]; then
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 --resolve "$APP_HOST:443:$ip" "$APP_URL" 2>/dev/null)
    case "$code" in 2??|3??) ok=1 ;; esac
    [ -n "$ok" ] && break
  fi
  [ $((i % 10)) -eq 0 ] && say "  still waiting (last response: ${code:-000})…"
  sleep 2
done
if [ -z "$ok" ]; then
  say "WARNING: could not confirm the public URL from here (last code: ${code:-000})."
  say "It often still works from other devices — try it before giving up."
fi

# ---- 5. Done ------------------------------------------------------------------------
printf '\n'
printf '\033[1;32m════════════════════════════════════════════════════════════\033[0m\n'
printf '\033[1;32m  DEMO IS LIVE — send this link to the client:\033[0m\n'
printf '\n'
printf '\033[1;33m  %s\033[0m\n' "$APP_URL"
printf '\n'
printf '  Admin login:  %s\n' "$ADMIN_EMAIL"
if [ -n "${DEMO_GENERATED_PW:-}" ]; then
  printf '  Password:     %s   (generated for this run only)\n' "$DEMO_GENERATED_PW"
else
  printf '  Password:     the ADMIN_PASSWORD from laravel/.env\n'
fi
printf '\n'
printf '  Keep this terminal open — closing it (or Ctrl+C) takes\n'
printf '  the demo offline. The link changes on every run.\n'
printf '  Logs: %s\n' "$LOGDIR"
printf '\033[1;32m════════════════════════════════════════════════════════════\033[0m\n'

wait
