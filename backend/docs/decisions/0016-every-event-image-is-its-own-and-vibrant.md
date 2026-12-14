# 0016: Every event image is its own, drawn from the event's details, and checked for lookalikes and dullness

Status: Accepted (2026-12-13)

## Context

Event imagery must follow six rules: every event gets its own generated promotional image; no event reuses another
event's image; the image comes from the event's own details (theme, location, cuisine, activities); it is
photorealistic, vibrant and professionally composed; generic, dull, empty or repetitive pictures are turned away; and
visually similar images are caught by perceptual hashing and regenerated.

Images are drawn offline by stable-diffusion.cpp (`sd-cli`, from Pinokio) with Realistic Vision 6 (SD 1.5). Generating
the demo events showed what that model needs: without a seed of its own every run comes out the same picture; given
several dishes it blends them into one heap; and it does not know Caribbean or regional dish names, so it guesses from
the words (escovitch fish came out as fried strips, curry goat with a goat's head on the plate).

## Decision

- **Its own brief.** `ImageGenerationService::promptFor` builds each brief from the event's photo subject
  (`subject_scenes`), city, the light at its start time, up to two activities found in its tagline, summary,
  category, public activities and performer roles (`activity_looks`), and the first dish on its menu. The dish is
  described by sight (`dish_looks`, keyed by food type, the name of its menu photo) and falls back to its menu name.
  The title is never in the brief: the model paints it as garbled lettering.
- **Its own seed.** `seedFor` derives a seed from the event, the kind and how many times it was generated before.
- **Checked before it is kept.** `ImageInspector` (GD only, no new dependency) reads every draw:
  - a 64-bit difference hash (dHash). A draw within `checks.similar_distance` (default 10 bits) of any other event's
    flyer or generated media is a lookalike. Flyers stored without a recorded hash, including host uploads, are
    hashed from their stored file. An exact copy (same SHA-1) is refused the same way.
  - brightness, colourfulness (Hasler and Süsstrunk) and contrast. Below `checks.min_brightness` (70),
    `checks.min_colourfulness` (55) or `checks.min_contrast` (35), the draw is dull.
- **Redrawn, not kept.** A lookalike or dull draw is deleted and drawn again with a new seed, up to
  `checks.max_tries` (default 3). When every try fails the job fails with each try's reason, and the event keeps its
  generated typographic flyer. The hash, readings, seed, tries and rejections are kept in the image's generation meta.
- **Still approved by a person.** Generated images are attached as `pending` with provenance `ai_generated`, as before.
  Rules 4 and 5 are not left to the checks alone.

## Consequences

- Thresholds come from the photos generated for the 20 demo events. Their colourfulness ran from 68 to 130, while the
  older SD 1.5 drafts that looked dull ran from 40 to 54. The closest two unrelated photos were 16 bits apart. Each
  threshold is a named setting (`IMAGE_CHECK_*`) so it can be tuned without code.
- A redraw costs another full generation (about 5 minutes on the local iGPU), so a rejected image can make a job take
  up to three times as long.
- Lookalike checks compare against every other event's images on each draw. That is quick for hundreds of events; for
  many thousands the hashes would want an index of their own.
- The checks catch dull and repeated pictures, not wrong ones: a vibrant picture of the wrong dish passes. That is
  what the visual dish descriptions and the approval step are for.
