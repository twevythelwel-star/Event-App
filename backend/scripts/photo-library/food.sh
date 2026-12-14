#!/usr/bin/env bash
# Turn generated menu drafts (food-out/*.png, from generate.sh food_queue.txt) into the menu photos the
# app serves: public/images/<key>.jpg at 1200x900 (4:3), upscaled with lanczos and centre-cropped.
#   OUT_DIR=scripts/photo-library/food-out SD_WIDTH=704 SD_HEIGHT=512 scripts/photo-library/generate.sh food_queue.txt
#   scripts/photo-library/food.sh
set -u
cd "$(dirname "$0")/../.."
ROOT="$(pwd)"
SRC="$ROOT/scripts/photo-library/food-out"
DEST="$ROOT/public/images"
FFMPEG="$(command -v ffmpeg || echo ffmpeg)"

for png in "$SRC"/*.png; do
  [ -f "$png" ] || continue
  name="$(basename "$png" .png)"
  "$FFMPEG" -y -loglevel error -i "$png" \
    -vf "scale=1200:900:force_original_aspect_ratio=increase:flags=lanczos,crop=1200:900" \
    -q:v 3 "$DEST/$name.jpg" \
    && echo "PUBLISHED $name.jpg" || echo "FAIL $name"
done
