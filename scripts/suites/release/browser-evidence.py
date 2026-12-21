"""Validate browser output from both batches. Never consume login or grant receipts."""
import argparse
import json
import struct
from pathlib import Path

from browser import guarded, check, WORKSPACE, LEGACY, ROUTES
from browser_runtime import stamp, sha
from browser_native import native

EVIDENCE = {'C075', 'C176', 'C253', 'C260', 'C281'}
PROJECTIONS = {
    'C075': ['job_ref', 'part_ref', 'quantity', 'route_ref', 'unit'],
    'C176': ['plot_ref', 'receipt_ref', 'received_at', 'sample_ref'],
    'C253': ['print_size', 'quantity', 'release_ref', 'selection_ref', 'unit'],
    'C260': ['book_ref', 'edition_ref', 'proof_ref', 'quantity', 'unit'],
    'C281': ['due_date', 'requirement_ref', 'tender_ref'],
    **{code: ['asset_ref', 'plant_code', 'site_ref'] for code in ('C153', 'C154', 'C155')},
    'C158': ['asset_ref', 'shift_ref', 'start_at', 'end_at'],
    'C160': ['section_ref', 'inspection_ref', 'status'],
    'C371': ['asset_ref', 'component_ref'],
}
EXPECTED = {
    'C004': {'operation': 'reserved kit and processed damage', 'available': 2},
    'C156': {'operation': 'queued internal assessment delivered', 'rebuilds': 1},
    'C157': {'operation': 'reviewed completion', 'closure': 'manual mine owner', 'crossAppClose': 'denied', 'outsider': 'denied'},
    'C159': {'operation': 'road defect request', 'workOrderAuthorised': False},
    'C161': {'operation': 'stock transfer', 'netKg': 10000},
    'C162': {'operation': 'compensating movement', 'netKg': 0},
}
EARLIER = {item for items in LEGACY.values() for item in items}


def read(path):
    return json.loads(path.read_bytes())


def validate(item):
    code = item['route']
    check(item['viewports'] == [390, 1440], code + ' has missing viewports')
    if code in EARLIER:
        if code in EXPECTED:
            expected = EXPECTED[code]
        else:
            check(item.get('fields') == PROJECTIONS[code], code + ' lookup fields changed')
            expected = {'operation': 'scoped lookup', 'fields': item['fields']}
        check(item == dict(expected, route=code, viewports=[390, 1440]), code + ' wrong guest outcome')
        return ['recipient'] if code == 'C162' else ['mapping', 'recipient']
    expected = 'standard-wizard' if code in EVIDENCE else 'lookup' if code == 'C442' else 'reviewed'
    check(code in ROUTES and item['recipient'] == expected and item['history'] == 'reopened'
          and item['revoked'] is False and item['owner'] == ('sent' if expected == 'reviewed' else 'granted'),
          code + ' incomplete owner/recipient setup')
    if code in EVIDENCE:
        result = item.get('mapping', {})
        check(result.get('fields') == PROJECTIONS[code] and result == {
            'beforeSend': 'withheld', 'sender': 'denied', 'decision': 'reviewed', 'persisted': True,
            'operation': 'independent review only', 'fields': result['fields']}, code + ' incomplete independent review')
        return ['owner', 'mapping', 'recipient']
    return ['owner', 'recipient']


def capture(folder, code, sides):
    hashes = {}
    for side in sides:
        for viewport, width in [('mobile', 390), ('desktop', 1440)]:
            name = side + '-' + viewport
            file = folder / f'{code}-{name}.png'
            with file.open('rb') as image:
                header = image.read(24)
            check(file.stat().st_size > 1000 and header[:8] == b'\x89PNG\r\n\x1a\n'
                  and struct.unpack('>I', header[16:20])[0] == width, code + ' missing ' + name)
            hashes[name] = sha(file)
    return hashes


def engine_batch(folders, expected):
    for folder in folders:
        receipt = folder / 'engine.json'
        check(receipt.is_file() and read(receipt) == expected, 'Missing or changed native guest runtime')


def report(host, dist, folders, require_engine=False):
    api = guarded(host)
    checks = {name: stamp(host, dist, name == 'legacy') for name in ['owner', 'legacy']}
    if require_engine or any((folder / 'engine.json').exists() for folder in folders):
        checks['guest'] = native(host)
        engine_batch(folders, checks['guest'])
    catalogue = read(api / 'resources/suites/catalogue.v1.json')
    pins = read(api / 'resources/suites/pack-pins.json')
    suites = {s['id']: s for s in catalogue['suites'].values()}
    routes = {}
    for folder in folders:
        check(WORKSPACE in folder.parents, 'Use an isolated browser run')
        run = read(folder / 'runtime.json')
        check(run['runtime'] == checks['legacy' if run['legacy'] else 'owner'] and run['action'] == 'send', 'Changed runtime or wrong action')
        cases = read(folder / 'owner-results.json')
        check(sorted(item['route'] for item in cases) == sorted(run['routes']), 'Incomplete batch')
        for item in cases:
            code = item['route']
            check(code not in routes and bool(run['legacy']) == (code in EARLIER), 'Wrong or duplicate batch ' + code)
            screenshots = capture(folder, code, validate(item))
            recipe = catalogue['routes'][code]
            selection = recipe['requested_by'][0]
            suite = suites[selection.split('-')[0]]
            apps = {}
            for end in ['source', 'destination']:
                app = recipe[end]
                pin = pins[catalogue['apps'][app]['slug']]
                package = host / 'catalogue' / app / 'pack'
                meta = read(package / 'pack.json')
                check(meta['version'] == pin['version'] and meta['softnArchiveSha256'] == sha(package / meta['softnArchive']),
                      app + ' changed archive')
                apps[end] = {'app': app, 'version': pin['version'], 'archive': meta['softnArchiveSha256']}
            detail = {k: item[k] for k in ['operation', 'fields', 'mapping', 'owner', 'recipient', 'history'] if k in item}
            routes[code] = {
                'suite': suite['id'], 'suiteVersion': suite['version'], 'selection': selection, **apps,
                'test': 'legacyJourney' if code in EARLIER else 'authorityJourney' if code in EVIDENCE else 'prepare + receive',
                'outcome': detail | EXPECTED.get(code, {}), 'screenshots': screenshots,
            }
    check(set(routes) == EARLIER | set(ROUTES) and len(routes) == 37, 'Missing upgraded journeys')
    return {'schema': 1, 'scope': 'Isolated loopback browser and synthetic data. No production sign-off.',
            'runtime': checks, 'viewports': [390, 1440], 'screenshots': sum(len(row['screenshots']) for row in routes.values()),
            'routes': dict(sorted(routes.items()))}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--host', required=True, type=Path)
    parser.add_argument('--dist', required=True, type=Path)
    parser.add_argument('--out', required=True, type=Path)
    parser.add_argument('--require-engine', action='store_true', help='Require matching browser_native.py runtime receipts')
    parser.add_argument('batches', type=Path, nargs='+')
    args = parser.parse_args()
    result = report(args.host.resolve(strict=True), args.dist.resolve(strict=True),
                    [p.resolve(strict=True) for p in args.batches], args.require_engine)
    with args.out.open('x', encoding='utf8') as out:
        json.dump(result, out, indent=2)
        out.write('\n')
    print('Validated', len(result['routes']), 'upgraded journeys and', result['screenshots'], 'screenshots.')


if __name__ == '__main__':
    main()
