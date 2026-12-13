#!/usr/bin/env bash
# Upscale generated drafts (768x512) to library size (1600x1067) with ffmpeg lanczos
# and move them into storage/app/photo-import for `php artisan photos:import`.
set -u
cd "$(dirname "$0")/../.."
ROOT="$(pwd)"
OUT="$ROOT/scripts/photo-library/out"
DEST="$ROOT/storage/app/photo-import"
FFMPEG="$(command -v ffmpeg || echo ffmpeg)"
mkdir -p "$DEST"

for png in "$OUT"/*.png; do
  [ -f "$png" ] || continue
  name="$(basename "$png")"
  target="$DEST/$name"
  if [ -f "$target" ]; then echo "SKIP $name (exists)"; continue; fi
  "$FFMPEG" -y -loglevel error -i "$png" -vf "scale=1600:1067:flags=lanczos" "$target" \
    && echo "UPSCALED $name" || echo "FAIL upscale $name"
done
