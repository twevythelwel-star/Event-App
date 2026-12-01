#!/usr/bin/env python3
"""Sync generated dish photos into config/visual_assets.php sample_photos.

For every queue.txt entry whose image exists in public/images/ and is not yet
catalogued, inserts a sample_photos entry into the right cuisine group.
Then runs apply-imageurls.py, images:optimize-samples and the FishFry seeder
when anything changed. Safe to run repeatedly (e.g. from a watcher loop).
"""
import json
import re
import subprocess
import sys
from pathlib import Path

BACKEND = Path(__file__).resolve().parents[2]
QUEUE = BACKEND / "scripts/dish-photos/queue.txt"
CONFIG = BACKEND / "config/visual_assets.php"
IMAGES = BACKEND / "public/images"
PHP = str(Path.home() / ".config/herd/bin/php84/php.exe")

CUISINE = {
    "rice_and_peas": "jamaican", "jerk_wings": "jamaican",
    "brown_stew_chicken": "caribbean", "conch_fritters": "caribbean",
    "plantain_chips": "caribbean", "steamed_fish_veg": "caribbean",
    "fried_snapper": "caribbean", "garlic_shrimp": "caribbean",
    "griot": "caribbean", "doubles": "caribbean", "roti": "caribbean",
    "yuca_fries": "latin_american", "street_tacos": "latin_american",
    "empanadas": "latin_american", "arepas": "latin_american",
    "pupusas": "latin_american", "ropa_vieja": "latin_american",
    "pernil": "latin_american", "cuban_sandwich": "latin_american",
    "bifana": "latin_american", "feijoada": "latin_american",
    "pao_de_queijo": "latin_american", "cafe_con_leche": "latin_american",
    "collard_greens": "american", "smothered_chicken": "american",
    "chicken_and_waffle": "american", "mac_and_cheese": "american",
    "bbq_sandwich": "american", "clam_chowder": "american",
    "low_country_boil": "american", "fried_shrimp": "american",
    "jollof_rice": "african", "puff_puff": "african", "injera_vegetable": "african",
    "chana_masala": "asian", "vegetable_curry": "asian", "momo_dumplings": "asian",
    "vegetable_samosas": "asian", "pad_thai": "asian", "banh_mi": "asian",
    "fried_dumplings": "asian", "pork_dumplings": "asian",
    "falafel_wrap": "middle_eastern",
    "fresh_lemonade": "drinks", "ginger_beer": "drinks", "sorrel_drink": "drinks",
    "carrot_juice": "drinks", "passion_fruit_juice": "drinks",
    "mango_lassi": "drinks", "sweet_tea": "drinks", "spiced_cider": "drinks",
    "arancini": "international",
    "beef_patty": "american", "kids_meal": "american",
    "vegetable_rice_bowl": "international", "steamed_vegetable_plate": "international",
}


def dish_label(slug: str) -> str:
    return slug.replace("_", " ").capitalize()


def main() -> int:
    text = CONFIG.read_text(encoding="utf-8")
    added = []

    for line in QUEUE.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#"):
            continue
        slug, file, matches, _prompt = line.split("|", 3)
        rel = f"images/{file}"
        if rel in text or not (IMAGES / file).is_file():
            continue
        group = CUISINE.get(slug)
        if group is None:
            print(f"no cuisine mapping for {slug}", file=sys.stderr)
            continue
        match_list = ", ".join(f"'{m.strip()}'" for m in matches.split(",") if m.strip())
        entry = f"            ['file' => '{rel}', 'dish' => '{dish_label(slug)}', 'matches' => [{match_list}]],\n"

        # Insert before the closing "        ]," of the target cuisine group.
        group_pat = re.compile(rf"( '{re.escape(group)}' => \[\n)(.*?)(        \],)", re.S)
        m = group_pat.search(text)
        if not m:
            print(f"group '{group}' not found in config", file=sys.stderr)
            continue
        text = text[: m.end(2)] + entry + text[m.end(2):]
        added.append(file)

    if not added:
        print("nothing new to sync")
        return 0

    CONFIG.write_text(text.replace("\r\n", "\n"), encoding="utf-8", newline="\n")
    print("catalogued:", ", ".join(added))

    subprocess.run([sys.executable, str(BACKEND / "scripts/dish-photos/apply-imageurls.py")], check=False)
    subprocess.run([PHP, "artisan", "images:optimize-samples"], cwd=BACKEND, check=False)
    subprocess.run([PHP, "artisan", "db:seed", "--class=FishFryEventsSeeder"], cwd=BACKEND, check=False)
    return 0


if __name__ == "__main__":
    sys.exit(main())
