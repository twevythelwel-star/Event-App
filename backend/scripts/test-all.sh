#!/usr/bin/env bash
#
# EventBite — comprehensive backend test runner
#
# Runs the full PHPUnit suite (unit + feature), the lint pass and the
# frontend asset build checks. Exits non-zero if any step fails.
#
# Usage:
#   bash scripts/test-all.sh            # everything
#   bash scripts/test-all.sh --fast     # unit tests only
#   bash scripts/test-all.sh --lint     # tests/lint_all.php only
#
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

MODE="all"
for arg in "$@"; do
  case "$arg" in
    --fast) MODE="fast" ;;
    --lint) MODE="lint" ;;
  esac
done

# Resolve a PHP binary: prefer php on PATH, then common Windows Herd/XAMPP locations.
PHP_BIN="$(command -v php || true)"
if [ -z "$PHP_BIN" ]; then
  for candidate in \
    "$HOME/.config/herd/bin/php.bat" \
    "/c/php/php.exe" \
    "/c/xampp/php/php.exe" \
    "/c/tools/php/php.exe"; do
    if [ -x "$candidate" ]; then PHP_BIN="$candidate"; break; fi
  done
fi
if [ -z "$PHP_BIN" ]; then
  echo "ERROR: PHP binary not found. Install PHP 8.3+ and retry." >&2
  exit 1
fi

echo "== EventBite test-all =="
echo "PHP: $PHP_BIN"
echo "Mode: $MODE"
echo ""

FAILED=0

run() {
  echo ""
  echo "----------------------------------------------------------------"
  echo ">> $*"
  echo "----------------------------------------------------------------"
  if "$@"; then
    echo "OK: $*"
  else
    echo "FAILED: $*" >&2
    FAILED=1
  fi
}

if [ "$MODE" = "all" ] || [ "$MODE" = "fast" ]; then
  run "$PHP_BIN" artisan config:clear --ansi
  if [ "$MODE" = "fast" ]; then
    run "$PHP_BIN" artisan test --testsuite=Unit
  else
    run "$PHP_BIN" artisan test
  fi
fi

if [ "$MODE" = "all" ] || [ "$MODE" = "lint" ]; then
  if [ -f tests/lint_all.php ]; then
    run "$PHP_BIN" tests/lint_all.php
  fi
fi

if [ "$MODE" = "all" ] && command -v npm >/dev/null 2>&1; then
  if [ -d node_modules ]; then
    run npm run build
  else
    echo ""
    echo "Skipping npm run build — run 'npm install' first."
  fi
fi

echo ""
if [ "$FAILED" -eq 0 ]; then
  echo "== ALL CHECKS PASSED =="
else
  echo "== CHECKS FAILED — see output above ==" >&2
fi
exit "$FAILED"
