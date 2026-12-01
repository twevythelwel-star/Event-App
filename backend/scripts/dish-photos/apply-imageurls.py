#!/usr/bin/env python3
"""Point seeded menu items at generated dish photos.

Reads scripts/dish-photos/queue.txt (slug|file|matches|prompt) and, for every
menu item whose name matches a generated sample and that has no imageUrl yet,
writes the sample path into database/seeders/data/us_cultural_events.json.
Run after generate.sh has produced the images; safe to re-run.
"""
import json
import re
import sys
from pathlib import Path

BACKEND = Path(__file__).resolve().parents[2]
QUEUE = BACKEND / "scripts/dish-photos/queue.txt"
CATALOG = BACKEND / "database/seeders/data/us_cultural_events.json"
IMAGES = BACKEND / "public/images"


def norm(s: str) -> str:
    return " " + re.sub(r"[^a-z0-9]+", " ", s.lower()) + " "


def main() -> int:
    samples = []  # (file_url, [match strings])
    for line in QUEUE.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#"):
            continue
        slug, file, matches, _prompt = line.split("|", 3)
        if not (IMAGES / file).is_file():
            continue
        samples.append((f"/images/{file}", [m.strip() for m in matches.split(",") if m.strip()]))

    def match(name: str):
        n = norm(name)
        for url, dishes in samples:
            for dish in dishes:
                d = norm(dish).strip()
                if d and f" {d} " in n:
                    return url
        return None

    catalog = json.loads(CATALOG.read_text(encoding="utf-8"))
    updated = 0
    for record in catalog:
        for item in record["menu"]:
            if item.get("imageUrl"):
                continue
            url = match(item["name"])
            if url:
                item["imageUrl"] = url
                updated += 1
                print(f"{item['name']} -> {url}")

    if updated:
        CATALOG.write_text(json.dumps(catalog, indent=2, ensure_ascii=False) + "\n", encoding="utf-8", newline="\n")
    print(f"{updated} menu items updated")
    return 0


if __name__ == "__main__":
    sys.exit(main())
