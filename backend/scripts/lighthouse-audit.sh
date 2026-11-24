#!/usr/bin/env bash
#
# EventBite — Lighthouse performance audit
#
# Boots (or assumes) a running dev server, then runs Lighthouse against the
# public pages and asserts the budgets configured in lighthouserc.json
# (performance >= 0.9, FCP <= 1.5s, LCP <= 2.5s, CLS <= 0.1,
#  TBT <= 200ms, TTI <= 3.5s).
#
# Usage:
#   bash scripts/lighthouse-audit.sh                 # assumes server on :8000
#   bash scripts/lighthouse-audit.sh http://host:port # custom base URL
#   LHCI=0 bash scripts/lighthouse-audit.sh          # single Lighthouse runs,
#                                                    # no @lhci/cli assert step
#
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

BASE_URL="${1:-http://127.0.0.1:8000}"

# Optional: start the PHP dev server if nothing is listening.
if ! curl -sf -o /dev/null "$BASE_URL" 2>/dev/null; then
  echo "No server at $BASE_URL — starting 'php artisan serve' on :8000..."
  PHP_BIN="$(command -v php || echo "$HOME/.config/herd/bin/php.bat")"
  "$PHP_BIN" artisan serve --host=127.0.0.1 --port=8000 &
  SERVER_PID=$!
  trap 'kill "$SERVER_PID" 2>/dev/null' EXIT
  for i in $(seq 1 30); do
    curl -sf -o /dev/null "$BASE_URL" 2>/dev/null && break
    sleep 1
  done
  curl -sf -o /dev/null "$BASE_URL" || { echo "ERROR: server did not start" >&2; exit 1; }
fi

if [ "${LHCI:-1}" = "0" ]; then
  # Direct lighthouse runs (requires the lighthouse CLI globally or via npx).
  URLS=("$BASE_URL/" "$BASE_URL/events" "$BASE_URL/discover")
  for url in "${URLS[@]}"; do
    echo ">> lighthouse $url"
    npx --yes lighthouse "$url" \
      --only-categories=performance,accessibility,best-practices,seo \
      --output=json --output=html \
      --output-path="storage/app/lighthouse/$(echo "$url" | sed 's#[^a-zA-Z0-9]#_#g').report"
  done
else
  # @lhci/cli honours lighthouserc.json budgets.
  if [ ! -f node_modules/@lhci/cli/package.json ] && ! command -v lhci >/dev/null 2>&1; then
    echo "Installing @lhci/cli locally for this audit..."
    npm install --no-save @lhci/cli
  fi
  LHCI_BIN=""
  if [ -f node_modules/.bin/lhci ]; then LHCI_BIN="node_modules/.bin/lhci"; else LHCI_BIN="lhci"; fi
  "$LHCI_BIN" autorun --config=lighthouserc.json
fi

echo ""
echo "Reports written under storage/app/lighthouse/"
echo "Review HTML/JSON reports; budgets enforced by lighthouserc.json."
