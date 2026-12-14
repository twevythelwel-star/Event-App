#!/usr/bin/env bash
# Generate photo-library and food images with stable-diffusion.cpp from Pinokio (local, offline).
# Reads a queue file: key|filename|prompt — writes <OUT_DIR>/<filename>.
#   scripts/photo-library/generate.sh                      event library drafts (queue.txt -> out/)
#   OUT_DIR=scripts/photo-library/food-out scripts/photo-library/generate.sh food_queue.txt
# The iGPU (Radeon 660M, shared memory) cannot hold the UNet compute buffer above
# ~768x512, so images are generated at SD 1.5's native size and upscaled afterwards
# (upscale.sh for the library, food.sh for menu photos).
# Every image gets its own seed (sd-cli would otherwise use 42 for all of them), and the
# shared style and negative prompt keep every picture vibrant, inviting and free of text.
set -u
cd "$(dirname "$0")/../.."
ROOT="$(pwd)"
MODELS="/c/pinokio/api/local-ai-image-generator/app/models"
SD="/c/pinokio/api/local-ai-image-generator/app/backend/win/vulkan/sd-cli.exe"
MODEL="${SD_MODEL:-$MODELS/Realistic_Vision_V6.0_NV_B1_fp16.safetensors}"
VAE="${SD_VAE:-$MODELS/vae-ft-mse-840000-ema-pruned.safetensors}"
WIDTH="${SD_WIDTH:-768}"
HEIGHT="${SD_HEIGHT:-512}"
OUT="$ROOT/${OUT_DIR:-scripts/photo-library/out}"
LOG="$ROOT/scripts/photo-library/progress.log"
QUEUE="${1:-queue.txt}"
mkdir -p "$OUT"

STYLE="vibrant saturated colours, bright cheerful lighting, mouth-watering, fun festive mood, photorealistic professional photography, sharp focus, high detail, 50mm lens"
NEG="swimsuit, bikini, nudity, raw meat, uncooked, live animal, animal head, text, words, letters, writing, label, watermark, logo, brand name, signature, blurry, out of focus, deformed, bad hands, extra fingers, extra limbs, cartoon, illustration, painting, 3d render, dull, gloomy, grey, washed out, dark, empty, sad, bored, low quality, lowres, jpeg artifacts"

VAE_ARGS=()
[ -f "$VAE" ] && VAE_ARGS=(--vae "$VAE")

while IFS='|' read -r key file prompt; do
  case "$key" in ''|\#*) continue;; esac
  target="$OUT/$file"
  if [ -f "$target" ]; then echo "SKIP $file (exists)" >>"$LOG"; continue; fi
  echo "=== $(date +%H:%M:%S) START $key -> $file" >>"$LOG"
  # A stable seed per image key, so a rerun redraws the same picture and no two keys share one.
  seed=$(( $(printf '%s' "$key" | cksum | cut -d' ' -f1) % 2147483647 + 1 ))
  for attempt in 1 2; do
    "$SD" -m "$MODEL" "${VAE_ARGS[@]}" -o "$target" -p "$prompt, $STYLE" -n "$NEG" -W "$WIDTH" -H "$HEIGHT" \
      --steps 25 --cfg-scale 6 --sampling-method dpm++2m --scheduler karras --seed "$seed" --vae-on-cpu >>"$LOG" 2>&1
    [ -f "$target" ] && break
    echo "RETRY $key (attempt $attempt failed)" >>"$LOG"
    sleep 10
  done
  if [ -f "$target" ]; then
    echo "DONE $file" >>"$LOG"
  else
    echo "FAIL generate $key" >>"$LOG"
  fi
done < "$ROOT/scripts/photo-library/$QUEUE"
echo "=== ALL DONE $(date +%H:%M:%S)" >>"$LOG"
