#!/usr/bin/env bash
# Reverse-order variant of generate.sh: processes queue_rev.txt so a second worker
# can generate the tail of the queue while generate.sh works forward. Skips any
# image that already exists, so the two workers converge in the middle.
set -u
cd "$(dirname "$0")/../.."
ROOT="$(pwd)"
SD="/c/pinokio/api/local-ai-image-generator/app/backend/win/vulkan/sd-cli.exe"
MODEL="/c/pinokio/api/local-ai-image-generator/app/models/v1-5-pruned-emaonly.safetensors"
PHP="$HOME/.config/herd/bin/php84/php.exe"
STAGE="$ROOT/scripts/dish-photos/out"
LOG="$ROOT/scripts/dish-photos/progress.log"
mkdir -p "$STAGE" "$ROOT/public/images"

NEG="text, watermark, logo, signature, blurry, deformed, extra limbs, cartoon, illustration, oversaturated"

while IFS='|' read -r slug file matches prompt; do
  case "$slug" in ''|\#*) continue;; esac
  target="$ROOT/public/images/$file"
  if [ -f "$target" ]; then echo "SKIP $file (exists)" >>"$LOG"; continue; fi
  echo "=== $(date +%H:%M:%S) START(rev) $slug -> $file" >>"$LOG"
  png="$STAGE/$slug.png"
  rm -f "$png"
  for attempt in 1 2; do
    "$SD" -m "$MODEL" -o "$png" -p "$prompt" -n "$NEG" -W 768 -H 512 --steps 18 --cfg-scale 7 --vae-on-cpu >>"$LOG" 2>&1
    [ -f "$png" ] && break
    echo "RETRY $slug (attempt $attempt failed)" >>"$LOG"
    sleep 10
  done
  if [ -f "$png" ]; then
    "$PHP" -r '$i=imagecreatefrompng($argv[1]); imagejpeg($i,$argv[2],88); imagedestroy($i);' "$png" "$target" \
      && echo "DONE $file" >>"$LOG" || echo "FAIL convert $slug" >>"$LOG"
  else
    echo "FAIL generate $slug" >>"$LOG"
  fi
done < "$ROOT/scripts/dish-photos/queue_rev.txt"
echo "=== REV ALL DONE $(date +%H:%M:%S)" >>"$LOG"
