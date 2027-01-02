"""Summarise a complete loopback dashboard run without publishing guest or session data."""
import argparse
from datetime import datetime, timezone
import hashlib
import json
from pathlib import Path
import subprocess

ROOT = Path(__file__).resolve().parents[2]
RESOURCES = ROOT / 'formlogic/backend/resources'
SIZES = [(1440, 960, 'Store', '#265b53', '#f9d46e'), (390, 844, 'SVG', '#543685', '#ffa477')]


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def verify(row, slug, size, choice, redesigned):
    width, height, logo, primary, secondary = size
    if not (row.get('ok') and row['slug'] == slug and row['entry'] == 'dashboard'
            and row['stage'] == 'complete' and row['session'] == 201 and row['workflow']
            and row['issues'] == [] and row['restored'] and row['width'] == width
            and (row['frameWidth'], row['frameHeight']) == (width, height)
            and row['brand'] == dict(scheme=choice, logo=logo, primary=primary, secondary=secondary)
            and row['applied']['logos']):
        raise ValueError('Incomplete dashboard, branding or workflow checks')
    clips = False
    for key in ('original', 'applied', 'final'):
        frame = row[key]
        if frame['width'] != width or frame['overflow'] > 1 or (frame['serif'] and not redesigned):
            raise ValueError('Guest layout check failed')
        clips |= bool(frame['clipped'])
    non_get = any(method != 'GET' and 200 <= status < 300 for method, _, status in row['actions'])
    return non_get, clips


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--projects', required=True, type=Path, help='Reviewed public stage')
    cli.add_argument('--results', required=True, type=Path, help='Private results directory from demo-workflows/host.py')
    cli.add_argument('--dist', required=True, type=Path)
    cli.add_argument('--report', required=True, type=Path)
    args = cli.parse_args()
    subprocess.run(['php', '-d', 'xdebug.mode=off', 'scripts/suites/pin-packs.php',
                    '--projects=' + str(args.projects.resolve(strict=True))], cwd=ROOT, check=True)
    ids = json.loads((RESOURCES / 'suites/catalogue.v1.json').read_bytes())['apps']
    # A redesigned app brings its own colours to choose from, and some a serif display face.
    designs = json.loads((RESOURCES / 'catalogue-designs.json').read_bytes())
    palettes = {**json.loads((RESOURCES / 'catalogue-palettes.json').read_bytes()), **designs}
    pins = (RESOURCES / 'suites/pack-pins.json').read_bytes().replace(b'\r\n', b'\n')
    slugs = {item['slug'] for item in ids.values()}
    if len(ids) != 281 or slugs != set(json.loads(pins)) or slugs != set(palettes):
        raise RuntimeError('Review guest and release inventory differences')
    totals = {str(size[0]): dict(passed=0, successfulNonGet=0, clippingFlags=[]) for size in SIZES}
    failed, timestamps, results = [], [], hashlib.sha256()
    for code, app in sorted(ids.items()):
        slug = app['slug']
        for i, size in enumerate(SIZES):
            path = args.results / f'{slug}-{size[0]}.json'
            try:
                data = path.read_bytes().replace(b'\r\n', b'\n')
                non_get, clips = verify(json.loads(data), slug, size, palettes[slug]['choices'][i]['name'], slug in designs)
            except (OSError, ValueError, TypeError, KeyError, IndexError):
                failed.append(path.name)
                continue
            totals[str(size[0])]['passed'] += 1
            totals[str(size[0])]['successfulNonGet'] += int(non_get)
            if clips:
                totals[str(size[0])]['clippingFlags'].append(code)
            results.update(hashlib.sha256(data).digest())
            timestamps.append(datetime.fromtimestamp(path.stat().st_mtime, timezone.utc).isoformat(timespec='seconds'))
    if failed:
        raise SystemExit('Review ' + str(len(failed)) + ' missing or failed cases, starting with ' + ', '.join(failed[:10]))
    report = {
        'scope': 'Local Chromium guest dashboard, one scenario per app at each viewport. No installed-suite, phone or provider verification.',
        'successfulNonGet': 'Cases with a 2xx guest response to a method other than GET. This includes queries sent by POST.',
        'clippingFlags': 'Potential clipped labels for manual review. These are separate from viewport overflow failures.',
        'apps': len(ids), 'viewports': totals,
        'firstResultUtc': min(timestamps), 'lastResultUtc': max(timestamps),
        'sha256': {
            'pins': hashlib.sha256(pins).hexdigest(),
            'results': results.hexdigest(),
            'uiIndex': digest(args.dist / 'index.html'),
            'phpWasm': digest(RESOURCES / 'softn-native/wasm/container/zipp-php.wasm'),
            'phpGlue': digest(RESOURCES / 'softn-native/wasm/container/zipp-php.glue.js'),
        },
    }
    args.report.parent.mkdir(exist_ok=True, parents=True)
    args.report.write_bytes((json.dumps(report, indent=2) + '\n').encode())
    print('Verified dashboard cases', len(timestamps))


if __name__ == '__main__':
    main()
