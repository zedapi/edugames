#!/usr/bin/env python3
import argparse
import hashlib
import io
import json
import re
import sys
from pathlib import Path

from PIL import Image

ROOT = Path(__file__).resolve().parent.parent
ASSETS = ROOT / 'public/assets'
LIMITS_KB = {600: 32, 900: 60, 1200: 90}
QUALITIES = range(88, 29, -2)
GROUND_CENTRE = {'meadow': 0.375, 'samarkand': 0.625, 'khiva': 0.375, 'steppe': 0.625}


def keys():
    config = (ROOT / 'config/games.php').read_text()
    block = config.split("'pictures' => [", 1)[1].split('\n        ],', 1)[0]
    return re.findall(r"'(\w+)' => \['tab' => '(\w+)'\]", block)


def source(folder, names):
    return next((folder / name for name in names if (folder / name).is_file()), None)


def see_through(path):
    with Image.open(path) as image:
        return image.convert('RGBA').getchannel('A').getextrema()[0] < 255


def four_to_three(image, centre):
    width, height = image.size
    box_width, box_height = min(width, height * 4 / 3), min(height, width * 3 / 4)
    left = min(max(width * centre - box_width / 2, 0), width - box_width)
    top = (height - box_height) / 2
    return image.crop(tuple(round(edge) for edge in (left, top, left + box_width, top + box_height)))


def encode(image, width):
    small = image.resize((width, width * 3 // 4), Image.LANCZOS)
    for quality in QUALITIES:
        held = io.BytesIO()
        small.save(held, 'WEBP', quality=quality, method=6)
        if held.tell() <= LIMITS_KB[width] * 1024:
            return held.getvalue(), quality
    raise SystemExit(f'cannot fit {width}px within {LIMITS_KB[width]} KB')


def main():
    parser = argparse.ArgumentParser(description='Cut the pictures of the grouping game to 600, 900 and 1200 px, 4 to 3.')
    parser.add_argument('masters', type=Path, help='folder with <key>.master.png, <key>.png or <key>.webp')
    parser.add_argument('--grounds', type=Path, default=ASSETS / 'game-backgrounds', help='folder with <key>-wide.webp')
    parser.add_argument('--partial', action='store_true', help='build what is there and keep the rest as it is')
    options = parser.parse_args()

    found, missing, holed = {}, [], []
    for key, tab in keys():
        ground = tab == 'grounds'
        names = [f'{key}-wide.webp'] if ground else [f'{key}.master.png', f'{key}.png', f'{key}.webp']
        path = source(options.grounds if ground else options.masters, names)
        if path is None:
            missing.append(key)
        elif see_through(path):
            holed.append(key)
        else:
            found[key] = (path, GROUND_CENTRE.get(key, 0.5) if ground else 0.5)

    if holed:
        sys.exit('see-through parts would turn black, paint a ground under: ' + ', '.join(holed))

    if missing and not options.partial:
        sys.exit('no master for: ' + ', '.join(missing))

    target = ASSETS / 'grouping'
    target.mkdir(parents=True, exist_ok=True)
    manifest_path = ASSETS / 'media-manifest.json'
    manifest = json.loads(manifest_path.read_text())
    total = 0

    for key, (path, centre) in found.items():
        image = four_to_three(Image.open(path).convert('RGB'), centre)
        line = []
        for width in LIMITS_KB:
            data, quality = encode(image, width)
            name = f'{key}-{width}'
            hashed = f'{name}.{hashlib.sha256(data).hexdigest()[:8]}.webp'
            for old in target.glob(f'{name}.*.webp'):
                old.unlink()
            (target / f'{name}.webp').write_bytes(data)
            (target / hashed).write_bytes(data)
            manifest[f'grouping/{name}.webp'] = f'grouping/{hashed}'
            total += len(data)
            line.append(f'{width}: {len(data) / 1024:.0f} KB q{quality}')
        print(f'{key:18} ' + '  '.join(line))

    manifest_path.write_text(json.dumps(dict(sorted(manifest.items())), indent=4, ensure_ascii=False) + '\n')
    print(f'{len(found)} pictures, {total / 1024:.0f} KB' + (f', missing: {", ".join(missing)}' if missing else ''))


if __name__ == '__main__':
    main()
