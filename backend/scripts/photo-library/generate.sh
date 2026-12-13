#!/usr/bin/env bash
# Generate event photo-library draft images with stable-diffusion.cpp (local, offline).
# Reads queue.txt: key|filename|prompt — writes scripts/photo-library/out/<filename>.
# The iGPU (Radeon 660M, shared memory) cannot hold the UNet compute buffer above
# ~768x512, so drafts are generated small and upscaled to 1600x1067 afterwards
# (upscale.sh) before photos:import stores them.
set -u
cd "$(dirname "$0")/../.."
ROOT="$(pwd)"
SD="/c/pinokio/api/local-ai-image-generator/app/backend/win/vulkan/sd-cli.exe"
MODEL="/c/pinokio/api/local-ai-image-generator/app/models/v1-5-pruned-emaonly.safetensors"
OUT="$ROOT/scripts/photo-library/out"
LOG="$ROOT/scripts/photo-library/progress.log"
QUEUE="${1:-queue.txt}"
mkdir -p "$OUT"

NEG="text, watermark, logo, signature, blurry, deformed, extra limbs, cartoon, illustration, oversaturated"

while IFS='|' read -r key file prompt; do
  case "$key" in ''|\#*) continue;; esac
  target="$OUT/$file"
  if [ -f "$target" ]; then echo "SKIP $file (exists)" >>"$LOG"; continue; fi
  echo "=== $(date +%H:%M:%S) START $key -> $file" >>"$LOG"
  png="$OUT/$file"
  rm -f "$png"
  for attempt in 1 2; do
    "$SD" -m "$MODEL" -o "$png" -p "$prompt" -n "$NEG" -W 768 -H 512 --steps 18 --cfg-scale 7 --vae-on-cpu >>"$LOG" 2>&1
    [ -f "$png" ] && break
    echo "RETRY $key (attempt $attempt failed)" >>"$LOG"
    sleep 10
  done
  if [ -f "$png" ]; then
    echo "DONE $file" >>"$LOG"
  else
    echo "FAIL generate $key" >>"$LOG"
  fi
done < "$ROOT/scripts/photo-library/$QUEUE"
echo "=== ALL DONE $(date +%H:%M:%S)" >>"$LOG"
