#!/usr/bin/env bash
# ============================================================================
# check.sh — everything that has to be true before this code ships.
#
#   ./check.sh              full run on this machine
#   ./check.sh --ci         skip inspection of the real .env files
#   ./check.sh env secrets  run only the named stages
#
# Stages: env · secrets · tests
#
# CI runs this exact script (see .github/workflows/audit.yml). That is the
# whole point: the previous arrangement had the checks written out as workflow
# steps, so "passes locally" and "passes in CI" were two different claims and
# only one of them could be made before pushing.
#
# --ci exists because a CI checkout has no secrets to inspect: the workflow does
# `cp .env.example .env`, so every credential is legitimately blank there. In
# that mode the env stage still verifies that .env.example documents everything
# the code reads — the half of the check that does not need real values.
#
# Nothing here installs dependencies or writes to a .env. A missing toolchain is
# reported with the command that fixes it; the frontend build is the one
# exception, because public/build is gitignored and the dashboard suite cannot
# run without it.
# ============================================================================
set -uo pipefail
cd "$(dirname "$0")"

CI_MODE=0
STAGES=()

for arg in "$@"; do
  case "$arg" in
    --ci)      CI_MODE=1 ;;
    -h|--help) sed -n '3,9p' "$0" | sed 's/^# \?//'; exit 0 ;;
    env|secrets|tests) STAGES+=("$arg") ;;
    *) printf 'unknown argument: %s (try --help)\n' "$arg" >&2; exit 2 ;;
  esac
done
[ ${#STAGES[@]} -eq 0 ] && STAGES=(env secrets tests)

if [ -t 1 ] && [ -z "${NO_COLOR:-}" ]; then
  BOLD=$'\033[1m'; RED=$'\033[31m'; GRN=$'\033[32m'; DIM=$'\033[2m'; OFF=$'\033[0m'
else
  BOLD=''; RED=''; GRN=''; DIM=''; OFF=''
fi

FAILED=()
stage() { printf '\n%s▸ %s%s\n' "$BOLD" "$1" "$OFF"; }
note()  { printf '%s         %s%s\n' "$DIM" "$1" "$OFF"; }
record() { [ "$1" -eq 0 ] || FAILED+=("$2"); }

# ---- toolchain -------------------------------------------------------------
# The venv is preferred but not required: CI installs into the system Python,
# and a contributor who has not created one yet should still get the env and
# secret stages rather than a hard stop.
if [ -x venv/bin/python ]; then PY=venv/bin/python; else PY="$(command -v python3 || true)"; fi
[ -n "$PY" ] || { printf '%spython3 not found%s\n' "$RED" "$OFF"; exit 2; }

wants() { printf '%s\n' "${STAGES[@]}" | grep -qx "$1"; }

# ---- env -------------------------------------------------------------------
if wants env; then
  stage "environment contract"
  if [ "$CI_MODE" -eq 1 ]; then
    "$PY" scripts/check_env.py --schema-only
  else
    "$PY" scripts/check_env.py
  fi
  record $? "env"
fi

# ---- secrets ---------------------------------------------------------------
if wants secrets; then
  stage "hard-coded credentials"
  "$PY" scripts/scan_secrets.py
  record $? "secrets"
fi

# ---- tests -----------------------------------------------------------------
if wants tests; then
  stage "assessment agent — pytest"
  if "$PY" -c 'import pytest' 2>/dev/null; then
    "$PY" -m pytest tests/ -q
    record $? "agent tests"
  else
    printf '%s  fail  %spytest not installed\n' "$RED" "$OFF"
    note "$PY -m pip install -r requirements.txt pytest httpx"
    FAILED+=("agent tests")
  fi

  stage "dashboard — phpunit"
  if ! command -v php >/dev/null; then
    printf '%s  fail  %sphp not found\n' "$RED" "$OFF"
    FAILED+=("dashboard tests")
  elif [ ! -d laravel/vendor ]; then
    printf '%s  fail  %slaravel/vendor missing\n' "$RED" "$OFF"
    note "cd laravel && composer install"
    FAILED+=("dashboard tests")
  else
    # Every test that renders a Blade view dies on @vite without the manifest,
    # and SecurityHeadersTest asserts the CSP nonce lands on the tags Vite
    # emits — so withoutVite() would hide the thing being tested. The assets
    # have to be real, which means building them when they are absent.
    if [ ! -f laravel/public/build/manifest.json ]; then
      note "building frontend assets (public/build is gitignored)"
      ( cd laravel && npm run build ) >/dev/null 2>&1 \
        || { printf '%s  fail  %snpm run build failed\n' "$RED" "$OFF"; FAILED+=("frontend build"); }
    fi
    ( cd laravel && php artisan test )
    record $? "dashboard tests"
  fi
fi

# ---- verdict ---------------------------------------------------------------
printf '\n'
if [ ${#FAILED[@]} -eq 0 ]; then
  printf '%s✓ all checks passed%s\n' "$GRN" "$OFF"
  exit 0
fi
printf '%s✗ failed: %s%s\n' "$RED" "$(IFS=', '; echo "${FAILED[*]}")" "$OFF"
exit 1
