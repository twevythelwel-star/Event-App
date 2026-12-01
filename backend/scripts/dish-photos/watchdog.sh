#!/bin/bash
# Watchdog: restart generate.sh if it dies before queue is done
cd "$(dirname "$0")/../.."
LOG=scripts/dish-photos/progress.log
while true; do
  sleep 120
  # queue done? check if all queue files exist
  remaining=0
  while IFS='|' read -r slug file rest; do
    [ -z "$slug" ] && continue
    [ -f "public/images/$file" ] || remaining=$((remaining+1))
  done < scripts/dish-photos/queue.txt
  if [ "$remaining" -eq 0 ]; then
    echo "=== $(date +%T) QUEUE COMPLETE ===" >> "$LOG"
    break
  fi
  if ! tasklist //FI "IMAGENAME eq sd-cli.exe" 2>/dev/null | grep -qi sd-cli; then
    # also check bash generate.sh is alive
    if ! ps -W 2>/dev/null | grep -i generate.sh >/dev/null; then
      echo "=== $(date +%T) WATCHDOG restart (remaining=$remaining) ===" >> "$LOG"
      nohup bash scripts/dish-photos/generate.sh >> "$LOG" 2>&1 &
    fi
  fi
done
