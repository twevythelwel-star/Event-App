#!/usr/bin/env bash
# Waits for generate.sh to finish the queue, upscales drafts to library size,
# then imports everything new into the photo library as pending_review.
set -u
cd "$(dirname "$0")/../.."
ROOT="$(pwd)"
LOG="$ROOT/scripts/photo-library/finish.log"
PHP="$HOME/.config/herd/bin/php84/php.exe"

echo "=== $(date +%H:%M:%S) waiting for generation" >>"$LOG"
until grep -q "ALL DONE" "$ROOT/scripts/photo-library/progress.log" 2>/dev/null; do
  sleep 120
done
echo "=== $(date +%H:%M:%S) generation done; upscaling" >>"$LOG"
bash "$ROOT/scripts/photo-library/upscale.sh" >>"$LOG" 2>&1
echo "=== $(date +%H:%M:%S) importing" >>"$LOG"
"$PHP" artisan photos:import storage/app/photo-import --user=4 >>"$LOG" 2>&1
"$PHP" scripts/photo-library/approve_pending.php >>"$LOG" 2>&1
echo "=== $(date +%H:%M:%S) finish complete" >>"$LOG"
