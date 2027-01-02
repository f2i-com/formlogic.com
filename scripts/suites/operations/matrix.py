"""Compile the release inventory. Never derive business success from installation or an inbox decision."""
import argparse
from collections import Counter
from hashlib import sha256
import json
import sys
import zipfile
from pathlib import Path

from profile import profile
from proof import PROOF, evidence
from qualify import DOC, HERE, ROOT, WORK, digest, read, require, sources, stats

OUT = DOC/'operational-matrix.json'
API = ROOT/'formlogic/backend'
RES = API/'resources/suites'
EVIDENCE = DOC/'operational-installations.json'
REPLAY = DOC/'operational-imports.json'
PINS = digest(RES/'pack-pins.json')
# The guest engine that ships with this checkout. Evidence made with another one does not count.
ENGINE = read(API/'resources/softn-native/provenance.json')['containerEngines']
EXPECTED = Counter(core=25, extension=91, alternative=84)
FIXTURES = PROOF + [DOC/'release-37.json', DOC/'progress.json', DOC/'inbox.json', DOC/'handoffs.json',
            DOC.parent/'connections/ledger.json', HERE/'scenarios.json', HERE/'blueprints.php',
            HERE/'InstalledSelectionsTest.php', EVIDENCE, REPLAY, RES/'catalogue.v1.json',
            RES/'pack-pins.json', ROOT/'scripts/suites/verify-imports.py']


def select_inventory(cat, progress):
    presets = {}
    for suite in cat['suites'].values():
        for opt in [dict(**suite['core'], kind='core', id=suite['id']), *suite['options']]:
            key = opt['id']
            require(key not in presets and key.startswith(suite['id']), 'Duplicate or misplaced start '+key)
            presets[key] = {k: opt[k] for k in ['kind', 'apps', 'routes']}
    require(presets == progress['presets'] and Counter(r['kind'] for r in presets.values()) == EXPECTED,
            'Selection drift. Reconcile catalogue plus progress.')
    return dict(sorted(presets.items()))


def inspect_apps(host):
    sys.path.insert(0, str(HERE.parent))
    from authorities.stage import backend
    models = {}
    for n in range(1,251):
        code = f'FL-{n:03}'
        root = host/'catalogue'/code/'pack'
        info = read(root/'pack.json')
        model = read(host/'docs/connections/schemas'/(code+'.json'))
        file = root/info['softnArchive']
        archive = sha256(file.read_bytes()).hexdigest()
        require(archive == info['softnArchiveSha256'], 'Invalid guest archive '+code)
        with zipfile.ZipFile(file) as z:
            require(len(z.namelist()) == len(set(z.namelist())), 'Duplicate entry '+code)
            guest = {f:z.read(f) for f in z.namelist() if not f.endswith('/') and
                     (f.startswith('backend/') or f=='manifest.json')}
        desc = json.loads(guest['manifest.json'])
        require(model['backend_sha256'] == backend(guest) and model['slug'] == info['slug']
                and info['version'] == desc['version'] and desc['databases'][0]['schemaVersion'] == model['schema_version'],
                'Unreviewed guest code or model '+code)
        models[code] = dict(slug=info['slug'], version=info['version'], schema=model['schema_version'],
                            archive=archive, backend=model['backend_sha256'], model=digest(host/'docs/connections/schemas'/(code+'.json')),
                            tables=len(model['tables']), sourceVersion=model['version'])
    return models


def reviewed(host, previous, samples, cat):
    if host:
        require(WORK in host.parents and sources(host) == samples['inputs'], 'Retest this candidate')
        api = host/'formlogic/backend'
        proof = read(host/'capabilities.json')
        pins = read(api/'resources/suites/pack-pins.json')
        blueprint = api/'resources/suites/blueprints.v1.json'
        require(proof['manifest'] == read(blueprint) and read(api/'resources/suites/catalogue.v1.json') == cat,
                'Build artifacts drifted')
        runtime = api/'resources/softn-native'
        php = runtime/'wasm/container/zipp-php.wasm'
        glue = runtime/'wasm/container/zipp-php.glue.js'
        expected = read(runtime/'provenance.json')['containerEngines']
        require(all(sha256(f.read_bytes()).hexdigest()==expected[f.name] for f in [php,glue]), 'Runtime mismatch')
        data = dict(packages=pins, compiler=proof, blueprints=sha256(blueprint.read_bytes()).hexdigest(),
                    models=inspect_apps(host), phpEngine={f.name:expected[f.name] for f in [php,glue]})
    else:
        data = previous
    def encoded_hash(document):
        return sha256((json.dumps(document,ensure_ascii=False,indent=2)+'\n').encode()).hexdigest()
    require(encoded_hash(data['compiler']['manifest']) == data['blueprints'] == samples['inputs']['resources/suites/blueprints.v1.json']
            and data['packages'] == read(RES/'pack-pins.json')
            and data['compiler']['manifest']['pins'] == samples['inputs']['resources/suites/pack-pins.json'] == PINS,
            'Unqualified release. Re-run all starts and comparisons.')
    for key, actual in samples['inputs'].items():
        if key == 'test':
            require(digest(HERE/'InstalledSelectionsTest.php') == actual, 'Changed installer test')
        elif key.startswith('src/Services/Suites/') and key not in {
                'src/Services/Suites/SuitePackage.php', 'src/Services/Suites/SuiteRoutes.php',
                'src/Services/Suites/SuiteBlueprint.php'}:
            require(digest(API/key) == actual, 'Retest installer change '+key)
    return data


def classify(key, blueprint, contract):
    kind = blueprint['workflow']
    if kind == 'lookup':
        return 'read only'
    if kind == 'return':
        return 'review completion evidence, no closure'
    if kind == 'review':
        return 'review request only'
    require(kind == 'native' and contract['actions'], 'Unknown operation '+key)
    if key in {'C156', 'C159'}:
        return 'suggested action in destination'
    return 'scoped approved action'


def mapping(key, blueprint, contract, ledger, handoffs):
    # Keep the proposed field paths separate from what a versioned runtime handler can release.
    # A reviewed alias need not be a SQL column. The adapter alone implements the transformation.
    if key in handoffs:
        case = handoffs[key]
        require(set(case['fields']) == set(blueprint['supportedFields']), 'Handoff drift '+key)
        return dict(handler=case['scope'], fields=case['fields'], destination='scoped handoff',
                    relationship=blueprint['requires'])
    return dict(handler=blueprint['recipe'], fields=blueprint['supportedFields'],
                contractFields=contract['fields'], relationship=contract['match'],
                reviewedPaths={k: v for k,v in (ledger.get('paths') or {}).items()
                               if k in blueprint['supportedFields']},
                transformations=ledger.get('transforms'), predicate=ledger.get('predicate'))


def generate(host=None):
    cat, progress = read(RES/'catalogue.v1.json'), read(DOC/'progress.json')
    presets = select_inventory(cat, progress)
    scenarios = read(HERE/'scenarios.json')
    previous = {} if host else read(OUT)['release']
    samples, imports = read(EVIDENCE), read(REPLAY)
    require(set(samples['starts']) == set(presets) and samples['summary'] == stats(samples['starts'])
            and samples['reuse'] == stats(samples['populated']) and set(samples['populated']) == set(scenarios)
            and len(scenarios) == 25 and len(samples['shards']) > 0 and samples['assertions'] >= 18000,
            'Incomplete installer run')
    release = reviewed(host, previous, samples, cat)
    pins, capabilities = release['packages'], release['compiler']
    require(len(release['models'])==250 and all(ENGINE[k]==v for k,v in release['phpEngine'].items()),
            'The guest engine changed. Repeat the installed trials on it')
    for key, model in release['models'].items():
        pin = pins[cat['apps'][key]['slug']]
        require(pin['schema']==model['schema'] and pin['version']==model['version'] and model['tables']>0,
                'Wrong schema '+key)
    manifest = capabilities['manifest']
    require(set(imports['apps']) == set(cat['apps']) and len(pins) == 281 and len(imports['apps']) == 281
            and imports['inputs']['resources/suites/pack-pins.json'] == PINS and len(imports['shards']) == 8
            and all(r['status'] == 'verified' and r['assertions'] > 0 for r in imports['shards']), 'Incomplete import run')
    for app, row in cat['apps'].items():
        replay = imports['apps'][app]
        require(replay['slug'] == row['slug'] and replay['version'] == pins[row['slug']]['version'],
                'Replay version drift '+app)
    ledger = {r['id']:r for r in read(DOC.parent/'connections/ledger.json')['connections']}
    handoffs = read(DOC/'handoffs.json')['cases']
    candidate = read(DOC/'release-37.json')
    limited = read(DOC/'inbox.json')['routes']
    require(candidate['pins'] == PINS and len(candidate['routes']) == 37, 'Requalify release')
    require(set(ledger) == set(manifest['routes']) == set(capabilities['flags']) == set(capabilities['contracts'])
            == {f'C{i:03}' for i in range(1,451)}, 'Blueprint inventory drift')
    suites, connections, usages, optional = {}, {}, [], {}
    for suite in cat['suites'].values():
        sid = suite['id']
        actor, app, expected, fallback = scenarios[sid]
        require(app in cat['apps'] and sid in samples['populated'], 'Missing industry evidence '+sid)
        suites[sid] = dict(name=suite['name'], actor=actor, responsibleApp=app, expected=expected,
                           scenario=suite['acceptance'], fallback=fallback, installed=True,
                           operationalSignoff=False, priorEvidence=progress['suites'][sid]['evidence'])
    for selection, preset in presets.items():
        for key in preset['routes']:
            row = cat['routes'][key]
            require(row['source'] in preset['apps'] and row['destination'] in preset['apps']
                    and selection in progress['routes'][key]['starts'], 'Missing pair '+selection+' '+key)
            usages.append(dict(suiteId=selection[:3], selectionId=selection, connectionId=key,
                               installation='passed', businessSignoff=False))
    require(len(usages) == 479 and len({(u['selectionId'],u['connectionId']) for u in usages}) == 479
            and sum(u['selectionId'] == u['suiteId'] for u in usages) == 126
            and {u['connectionId'] for u in usages} == set(ledger), 'Connection usage drift')
    for key, design in sorted(cat['routes'].items()):
        p = progress['routes'][key]
        if key.startswith('X'):
            optional[key] = dict(source=p['source'], destination=p['destination'], status=p['status'],
                                 next=p['next'], enabled=False, suites=[k for k,s in progress['suites'].items()
                                                                       if key in s['optionalProposals']])
            continue
        bp, contract = manifest['routes'][key], capabilities['contracts'][key]
        old = ledger[key]
        for end in ('source','destination'):
            app = design[end]
            require(old[end] == p[end] == app and pins[cat['apps'][app]['slug']]['version'] == bp['requiredVersions'][end],
                    'Route version drift '+key)
        operation = classify(key, bp, contract)
        permissions = ['owner consent', 'same business and site', 'active app access', 'scoped read']
        if bp['workflow'] != 'lookup':
            permissions.append('named action only')
        reviewer = ('named reader' if bp['workflow']=='lookup' else 'independent member') if bp['independent'] else 'owner or scoped delegate'
        tests = dict(installation='InstalledSelectionsTest::testReviewedStarts', adapter=p['tests'],
                     evidence=p['evidence'], command=p['check'])
        if key in candidate['routes']:
            tests['combined'] = candidate['routes'][key]['checks']
        if key in limited:
            tests['inbox'] = dict(group=limited[key]['group'], versions=limited[key]['versions'])
        connections[key] = dict(source=design['source'], destination=design['destination'],
            versions=bp['requiredVersions'], purpose=design['purpose'], operation=operation,
            actions=contract['actions'], mapping=mapping(key, bp, contract, old, handoffs), requires=bp['requires'],
            permissions=permissions, flags=capabilities['flags'][key], reviewer=reviewer, revision=bp['adapterRevision'],
            status='preconfigured, consent required', enabledByInstall=False, tests=tests,
            verification=dict(installedPair=True, businessSignoff=False),
            limit=p['limitation'], remaining='Prove advertised outcome, denial, replay, withdrawal and recovery in each selection.')
    require(len(optional) == 31, 'Proposal drift')
    matrix = dict(schema=2, pins=PINS, blueprints=release['blueprints'],
                inputs={},
                scope='Suite release build on disposable workspaces. Join usages by connectionId. Fields are ceilings, never grants.',
                selectionGates=['SUITES_DISCOVERY','SUITES_INSTALL'], pilot='SUITES_ROLLOUT', release=release,
                suites=suites, selections=presets, connections=connections, usages=usages, optional=optional)
    if host:
        # The paused profile follows from the selections, flags and digests above. A check compares it and never writes it.
        (DOC/'suites.env.example').write_bytes(profile(matrix,'production','S16',[]).encode())
    matrix['inputs'] = {f.relative_to(ROOT).as_posix():digest(f) for f in FIXTURES}
    return evidence(matrix,samples["inputs"],limited,candidate["routes"])


if __name__ == '__main__':
    cli = argparse.ArgumentParser(description=__doc__)
    mode = cli.add_mutually_exclusive_group(required=True)
    mode.add_argument('--host', type=Path)
    mode.add_argument('--check', action='store_true')
    cli.add_argument('--resume',help='Show a connection, selection or suite after checking the full matrix')
    args = cli.parse_args()
    report = generate(args.host.resolve() if args.host else None)
    payload = (json.dumps(report, indent=2, ensure_ascii=False)+'\n').encode()
    if args.check:
        require(OUT.read_bytes().replace(b'\r\n', b'\n') == payload, 'Regenerate matrix against qualified host')
    else:
        OUT.write_bytes(payload)
    if args.resume:
        view={k:v[args.resume] for k,v in report.items() if isinstance(v,dict) and args.resume in v}
        require(view,'Unknown suite, selection or route')
        view['usages']=[u for u in report['usages'] if args.resume in (u['suiteId'],u['selectionId'],u['connectionId'])]
        print(json.dumps(view,indent=2))
    print('25 core + 91 extension + 84 alternative starts, 281 replays, 450 adapter contracts, 479 uses, 31 proposals')
