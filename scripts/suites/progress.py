"""Rebuild the offline release ledger. No customers, credentials or DB connection."""
import argparse
import hashlib
import json
import math
from pathlib import Path
import re
import subprocess
import sys

from authorities.stage import installed_report
from handoffs.matrix import verify_report
from handoff_evidence import verify as verify_handoff_browser
from release.evidence import validate as verify_combined_release

BASE = Path(__file__).resolve().parents[2]
DOC = BASE / 'docs/suites'
RES = BASE / 'formlogic/backend/resources'
CAT, PINS = RES / 'suites/catalogue.v1.json', RES / 'suites/pack-pins.json'
AD, EXT = RES / 'workspace/suite-adapters.v1.json', RES / 'workspace/suite-extensions.v1.json'
EVIDENCE = DOC / 'verification.json'
TRACK = DOC / 'progress.json'


def read(p):
    return json.loads(p.read_text(encoding='utf8'))


def digest(p):
    return hashlib.sha256(p.read_bytes().replace(b'\r\n', b'\n')).hexdigest()


def require(condition, message):
    if not condition:
        raise SystemExit(message)


def site_receipt():
    """What FormLogic.com really received. A receipt is checked against the qualification it was made from and is
    never rewritten: a later release of the packages needs a deployment and a receipt of its own."""
    receipt = read(DOC / 'site-14.json')
    archived = DOC / 'site-14-qualification.json'
    require(digest(archived) == '3655bf5fb05b371708878c5352ec4305e8f55bb2d22ce5b7404e621982b038ca',
            'Unexpected historical qualification. Do not rewrite production evidence.')
    prior = read(archived)
    require(receipt['packagePins'] == prior['pins']
            and receipt['staging']['routes'] == sorted(prior['routes'])
            and receipt['live']['verifiedVersions'] == {k: v['version'] for k, v in prior['apps'].items()},
            'The site receipt covers another release than its archived qualification.')
    results = receipt['staging']['reports']
    require({k: {field: row[field] for field in ('count', 'assertions')} for k, row in results.items()}
            == prior['tests'], 'Deployment receipt and archived tests disagree.')
    return receipt, prior


def same_coverage(candidate, prior):
    """A new qualification may not test less than the one that was deployed."""
    require(set(prior['routes']) == set(candidate['routes']) and set(prior['apps']) == set(candidate['apps'])
            and all(prior['routes'][k]['checks'] == v['checks'] for k, v in candidate['routes'].items()),
            'The release covers other routes, apps or checks than the deployed one.')
    require(prior['tests'].keys() == candidate['tests'].keys()
            and all(candidate['tests'][key]['count'] == baseline['count']
                    and candidate['tests'][key]['assertions'] >= baseline['assertions']
                    for key, baseline in prior['tests'].items()),
            'Missing checks or reduced assertion coverage since site qualification.')


def emit(p, v, check=False):
    body = json.dumps(v, indent=2, ensure_ascii=False) + '\n'
    if check:
        require(p.exists() and p.read_text(encoding='utf8') == body, f'Out of date: {p.name}')
    else:
        p.write_bytes(body.encode())


def record(logs, presets, hashes):
    rows = {}
    assertions = 0
    for log in logs:
        raw = log.read_text(encoding='utf8')
        result = re.search(r'OK \(1 test, ([0-9]+) assertions\)\s*$', raw)
        require(result, f'Incomplete shard: {log}')
        assertions += int(result.group(1))
        for line in raw.splitlines():
            if not line.startswith('Verified '):
                continue
            key, apps, routes, plan, submit, home = json.loads(line[9:])
            require(key in presets and key not in rows, f'Unknown or repeated {key}')
            require((apps, routes) == (len(presets[key]['apps']), len(presets[key]['routes'])), key)
            rows[key] = dict(apps=apps, routes=routes, planMs=plan, enqueueWithReplayMs=submit, workerAndHomeMs=home)
    require(len(rows) == 200, 'Record all 200 starts together')
    head = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=BASE, text=True).strip()
    emit(EVIDENCE, dict(baseCommit=head, source='working tree including local suite changes',
                        test='SuiteInstallationTest::testReleasedCoresAndIndependentStarts',
                        scope='Disposable MySQL and SQLite. No grants. Pack import, reuse, job replay and home only.',
                        inputs=hashes, shards=len(logs), assertions=assertions, starts=dict(sorted(rows.items()))))


TRIALS = {
    'S01': 'SuiteRoutesTest. Existing FL-243 reused for C001 with no serial disclosed. Private C004 reserved one kit on replay. Two good drills became available and one damaged drill stayed in maintenance. No C002 work order or C003 cost posting.',
    'S03': 'SuiteSiteDiaryTest. The private X001 CLI test links one verified property and a separately installed site diary. No defect closure or sign-off.',
    'S08': 'SuitePickupReviewTest. Separate private X002 tested the ready transition and one review ticket. The cake and batch chain remains outstanding.',
    'S10': 'SuiteFactoryTest. The C137 lookup exposed approved revision A without changing the receiving component. Revision B required fresh approval. Six unavailable routes rejected preview.',
    'S12': 'SuiteRoutesTest and SuiteQuarryTest. Nine private core subsets plus a separate stock movement and compensating reversal through C161 and C162. No production grants.',
    'S25': 'SuiteRoutesTest. An accepted FL-242 version remained unchanged after actuals informed a future estimate. FL-250 used manual entry. C294 did not post any costs.',
}


def industry_report(data, proof, status):
    lines = ['# Industry scenarios and release limits', '',
             'This table records the stock baseline. See the [combined candidate](OPERATIONAL-STATUS.md) for the latest installed scenarios.', '',
             'Each start below passed installation and home checks. A guide example identifies the intended outcome. '
             'Only the additional evidence column reports suite-level business tests. '
             'All other guide scenarios still need end-to-end qualification. Individual app and adapter tests are tracked separately.',
             '', '[Machine-readable ledger](progress.json) · [Connection evidence](route-verification.md) · [Installation samples](verification.json)', '',
             '| Industry | Starts tested | Guide example | Additional evidence |',
             '| --- | ---: | --- | --- |']
    for s in sorted(data['suites'].values(), key=lambda s: s['id']):
        key = s['id']
        starts = [key] + [o['id'] for o in s['options']]
        require(all(i in proof['starts'] for i in starts), key)
        available = [r for r in s['core']['routes'] if r in status['publicVersionMatch']]
        suffix = 'Core with matching version and local eligibility – ' + ', '.join(available) + '.' if available else 'No eligible core route matches the public versions.'
        limited = [r for r in s['core']['routes'] if r in status['publicTrialMatch']]
        if limited:
            suffix += ' Limited reviews or lookups tested with the installed pair - ' + ', '.join(limited) + '.'
        example = s['acceptance'].replace('|', r'\|')
        lines.append(f"| {key} · {s['name']} | {len(starts)} | {example} | {TRIALS.get(key, 'Installer only.')} {suffix} |")
    return '\n'.join(lines) + '\n'


INDEPENDENT = {'roster', 'media', 'sourcing', 'finance', 'release'}
BROWSER_TRIALS = {'C029': 'finance', 'C306': 'asset', 'C094': 'visit', 'C208': 'window', 'C398': 'supply', 'C410': 'member', 'C435': 'schema'}


def trial_gates(trial, policies):
    gates = ['SUITES_DELIVERY', 'WORKSPACE_READ']
    if trial['scope'] == 'review':
        gates.extend(['SUITES_REVIEW_INBOX', 'WORKSPACE_WRITE', 'WORKSPACE_EVENTS'])
    if trial['group'] == 'roster':
        gates.append('SUITES_ROSTER_REVIEW')
    if trial['group'] == 'service':
        gates.append('SUITES_SERVICE_REVIEW')
    if trial['group'] == 'media':
        gates.append('SUITES_MEDIA_REVIEW')
    if trial['group'] == 'sourcing':
        gates.append('SUITES_SOURCING_REVIEW')
    if trial['group'] == 'supplemental':
        gates.append('SUITES_SUPPLEMENTAL_REVIEW')
    if trial['group'] == 'release':
        gates.append('SUITES_RELEASE_REVIEW')
    if trial['group'] == 'finance':
        gates.append('SUITES_FINANCE_REVIEW')
    if trial['group'] == 'assets':
        gates.append('SUITES_ASSET_REVIEW')
    private = trial['group'] in ('assets', 'release', 'supplemental', 'sourcing', 'media', 'service', 'roster', 'handoff', 'membership', 'support', 'vacancy') or (
        trial['group'] in ('lookup', 'finance') and 'private' in policies)
    if private or trial['scope'] == 'lookup':
        gates.append('SUITES_EXTRA_LOOKUPS')
    if private:
        gates.append('SUITES_PRIVATE_LOOKUPS')
    return gates


def remaining_report(pending, ledger, progress, private, site):
    lines = ['# Suite connections unavailable on the released packages', '',
             'The released packages cannot perform these workflows. Earlier guest or policy tests may cover only part of a route. '
             'Each row links to the recorded evidence and describes the outstanding requirement. '
             'All of these pairs also passed [installed refusal checks](unavailable.json) with every review family on. '
             'A successful recheck alone does not authorise activation. See [the proposed scope changes](authority-gaps.md).', '',
             'Run `python -B scripts/suites/progress.py --check --resume C442` with any ID below for its app versions, fields and test references. '
             'Use `python -B scripts/connections/recheck.py ID` to list the existing installed tests. '
             'Re-run them in isolated databases using [the verification instructions](route-verification.md).', '']
    lines += ['## Suite release build only', '',
              'The published apps hold the code for these 25 workflows. An ordinary FormLogic release refuses them, because only '
              '[the suite release build](release-37.md) has the host side. ' + site,  '',
              'Five use [owner releases](authority-trials.md) of the source app. '
              'The other 20 use [paired handoffs](paired-handoffs.md) with separate review permissions or a read-only lookup.', '',
              '| ID | Source → destination | Tested versions | Missing from an ordinary release |', '|---|---|---|---|']
    for key, pair in sorted(private.items()):
        reason = ledger[key]['reason'].replace('|', r'\|').replace('\n', ' ')
        versions = pair['sourceVersion'] + ' → ' + pair['destinationVersion']
        lines.append(f"| {key} | {pair['source']} → {pair['destination']} | {versions} | {reason} |")
    if pending:
        lines += ['', '## No installed workflow in any tested build', '']
    for mode, keys in sorted(pending.items()):
        lines.extend([f'## {mode} ({len(keys)})', '', '| ID | Source → destination | Required controls | Evidence or dependency |',
                      '|---|---|---|---|'])
        for key in keys:
            item = progress[key]
            record = ledger[key]
            scope = ', '.join(item['policies'])
            reason = record['reason'].replace('|', r'\|').replace('\n', ' ')
            test = '../connections/' + record['checkpoint']
            lines.append(f"| [{key}]({test}) | {item['source']} → {item['destination']} | {scope} | {reason} |")
        lines.append('')
    return '\n'.join(lines)


def unavailable_proof(keys, args, inbox):
    path = DOC / 'unavailable.json'
    test = 'formlogic/backend/tests/Integration/SuiteUnavailableTest.php'
    inputs = {test: digest(BASE / test), **inbox['inputs']}
    if args.record_denials:
        require(not args.check, 'Record and check separately')
        raw = args.record_denials.read_text(encoding='utf8')
        ids = sorted(re.findall(r'^Unavailable proof (C[0-9]{3})\s*$', raw, re.M))
        result = re.search(r'OK \((\d+) tests?, (\d+) assertions\)\s*$', raw)
        require(result and ids == sorted(keys) and int(result[1]) == len(keys),
                'Incomplete or unexpected unavailable route checks')
        emit(path, dict(test=test, inputs=inputs, routes=ids, assertions=int(result[2]),
                        scope='Each pair installed. Unavailable contracts still denied with the review gates on.'))
    proof = read(path)
    require(proof['routes'] == sorted(keys) and proof['inputs'] == inputs and proof['assertions'] > 0,
            'Rerun the unavailable route checks against this build')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--check', action='store_true')
    parser.add_argument('--record-denials', type=Path, metavar='UNAVAILABLE-TEST-LOG',
                        help='Record only the exact set of failed-closed installed route checks')
    parser.add_argument('--record', nargs='+', type=Path, metavar='PASSING-SHARD-LOG')
    parser.add_argument('--resume', nargs='?', const='next', metavar='CONNECTION-ID',
                        help='Show the pending queues or the current evidence and next action for an ID')
    args = parser.parse_args()
    data, pins, adapters, extensions = read(CAT), read(PINS), read(AD)['routes'], read(EXT)
    hashes = {p.name: digest(p) for p in [CAT, PINS, AD, EXT]}
    ledger = {r['id']: r for r in read(BASE / 'docs/connections/ledger.json')['connections']}
    presets = {}
    suites = {}
    apps = {key: dict(slug=a['slug'], version=pins[a['slug']]['version'], starts=[])
            for key, a in data['apps'].items()}
    imports = read(DOC / 'imports.json')
    guests = read(DOC / 'guest.json')
    public = read(DOC / 'public-browser.json')
    require(guests['apps'] == 281 and guests['sha256']['pins'] == hashes[PINS.name]
            and set(guests['viewports']) == {'390', '1440'}
            and all(v['passed'] == 281 for v in guests['viewports'].values()), 'Guest report does not cover these pins')
    require(not public['errors'] and not public['plans'] and public['uniqueRoutesCompared'] == len(adapters)
            and len(public['verified']) == 25, 'Public browser evidence is incomplete')
    observed = {r['slug']: r for r in public['verified']}
    require(len(pins) == len(apps) == 281 and imports['inputs']['resources/suites/pack-pins.json'] == hashes[PINS.name],
            'Check pack pins and importer evidence')
    for key, app in apps.items():
        require(all(imports['apps'][key][col] == app[col] for col in ('slug', 'version')), key)
        app['verifiedImportShard'] = imports['apps'][key]['shard']
        app['proposals'] = sorted(k for k, ext in extensions.items() if key in [ext['source'], ext['destination']])
    for spec in data['suites'].values():
        key = spec['id']
        case = observed[spec['slug']]
        require(sorted(case['widths']) == [360, 1440] and case['apps'] == len(spec['core']['apps'])
                and case['routes'] == len(spec['core']['routes']), f'{key} public browser mismatch')
        suites[key] = dict(slug=spec['slug'], phase=spec['phase'], acceptance=spec['acceptance'],
                           core=spec['core']['routes'], optionalProposals=spec['optional_proposals'],
                           evidence=TRIALS.get(key, 'Installation and home only. Domain scenario needs separate evidence.'))
        for start in [dict(id=key, kind='core', **spec['core'])] + spec['options']:
            k = start['id']
            require(k not in presets, k)
            presets[k] = {s: start[s] for s in ['kind', 'apps', 'routes']}
            for app in start['apps']:
                apps[app]['starts'].append(k)
    require(len(suites) == 25 and len(presets) == 200, 'Incomplete starts')
    require(sum(bool(app['starts']) for app in apps.values()) == 250
            and all(a['starts'] or a['proposals'] for a in apps.values()), 'Listing without a start or proposal')
    require(sorted(k for s in suites.values() for k in s['optionalProposals']) == sorted(extensions), 'Extension drift')
    require(set(data['routes']) == set(adapters) == set(ledger) | set(extensions), 'Route inventory drift')
    if args.record:
        require(not args.check, 'Use --record and --check separately')
        record(args.record, presets, hashes)
    proof = read(EVIDENCE)
    require(proof['inputs'] == hashes, 'Release changed. Repeat installed preset matrix before recording.')
    require(proof['assertions'] > 0, 'Missing matrix assertions')
    require(presets.keys() == proof['starts'].keys(), 'Missing installation evidence')
    for key, row in proof['starts'].items():
        require([row['apps'], row['routes']] == [len(presets[key][f]) for f in ('apps', 'routes')], key)
    subprocess.run([sys.executable, '-B', str(BASE / 'scripts/suites/verify-inbox.py'), '--check'], cwd=BASE, check=True)
    live = json.loads(subprocess.check_output(['php', 'scripts/suites/trials.php'], cwd=BASE))
    inbox = read(DOC / 'inbox.json')
    trials = inbox['routes']
    verification_groups = {k: row['group'] for row in inbox['runs'] for k in row['routes']}
    require(set(BROWSER_TRIALS) <= set(trials), 'Browser verification must match installed trials')
    require(set(live) == set(ledger), 'Missing adapter version checks')
    progress = {}
    private = installed_report(read(DOC / 'authority-trials.json'), ledger)
    handoffs = verify_report(read(DOC / 'handoffs.json'), ledger)
    verify_handoff_browser(read(DOC / 'paired-browser.json'))
    require(not set(private).intersection(handoffs), 'Duplicate guest authority')
    private = {**private, **handoffs}
    lists = {name: [] for name in ['privateAuthority', 'fullyVerified', 'eligibleSubset', 'installedIneligible', 'noInstalledPath',
                                   'proposalOnly', 'privateReviewTrial', 'publicVersionMatch', 'limitedReview',
                                   'limitedLookup', 'privateVersionRequired', 'publicTrialMatch']}
    for key, detail in sorted(adapters.items()):
        spec = data['routes'][key]
        require(not spec['enabled'], key)
        for col in ('source', 'destination', 'fields', 'stage', 'workflow'):
            require(detail[col] == spec[col], f'{key} {col}')
        versions = {end: apps[spec[end]]['version'] for end in ('source', 'destination')}
        starts = sorted(k for k, v in presets.items() if key in v['routes'])
        require(starts == sorted(spec['requested_by']), key)
        if key in ledger:
            original = ledger[key]
            require(starts and original['stage'] == detail['stage'] and original['fingerprint'] == detail['fingerprint'], key)
            bucket = ('eligibleSubset' if detail['eligible'] else 'installedIneligible'
                      if detail['workflow'] else 'noInstalledPath')
            version_match = live[key]['baselineMatch']
            require(not version_match or detail['eligible'], f'Implicit eligibility {key}')
            if detail['eligible'] and not version_match:
                lists['privateVersionRequired'].append(key)
            if version_match:
                lists['publicVersionMatch'].append(key)
            todo = {'eligibleSubset': 'Verify current host and request explicit owner approval for the supported subset.'
                    if version_match else 'Qualify required versions against released packages before review.',
                    'installedIneligible': 'Resolve review or access limitations and requalify. Keep suite grant blocked.',
                    'noInstalledPath': 'Qualify an installed source and receiver for the restricted contract, denial and replay.'}[bucket]
            restriction = spec['limit']
            command = f'python -B scripts/connections/recheck.py {key}'
            evidence = 'docs/connections/' + original['checkpoint']
            if key in trials:
                trial = trials[key]
                require(not detail['eligible'] and trial == live[key]['trial'], f'Unexpected trial {key}')
                bucket = 'limitedReview' if trial['scope'] == 'review' else 'limitedLookup'
                if trial['publicVersionMatch']:
                    lists['publicTrialMatch'].append(key)
                command = 'python -B scripts/suites/verify-inbox.py --check'
                todo = ('Owner decision only. Qualify native action and recovery separately.' if bucket == 'limitedReview'
                        else 'Lookup only. Qualify omitted fields and keep destination commands disabled.')
                if trial['group'] in INDEPENDENT:
                    todo = 'An owner proposes and a different member decides. Qualify native action and recovery separately.'
                if trial['group'] == 'finance':
                    todo = 'Independent evidence review only. No posting, billing, settlement, renewal or guest edits.'
                evidence = 'docs/suites/inbox.json#' + key
            elif key in private:
                require(bucket == 'noInstalledPath', 'Requalify released and private versions separately for ' + key)
                bucket = 'privateAuthority'
                command = 'python -B scripts/suites/authorities/stage.py --check'
                evidence = 'docs/suites/authority-trials.json#' + key
                todo = 'Suite release build only. Review membership, app versions and scopes before an owner releases a record.'
                if key in handoffs:
                    command = 'python -B scripts/suites/handoffs/matrix.py --check'
                    evidence = 'docs/suites/handoffs.json#' + key
                    todo = 'Suite release build only. Review the host permission and the external evidence before adoption.'
            elif bucket == 'noInstalledPath':
                todo = original['reason'] + ' Recheck the installed pair before adding an owner workflow.'
        else:
            bucket = 'privateReviewTrial' if key in ('X001', 'X002') else 'proposalOnly'
            restriction = extensions[key]['blocker']
            command = ('php formlogic/backend/vendor/bin/phpunit -c formlogic/backend/phpunit.xml '
                       'formlogic/backend/tests/Unit/SuiteExtensionTest.php')
            evidence = 'formlogic/backend/resources/workspace/suite-extensions.v1.json#' + key
            todo = ('Qualify the private Food Orders transition on a released pack. Review only.'
                    if key == 'X002' else 'Replace the synthetic proposal with an installed, scoped review and replay test.')
            if key == 'X001':
                evidence = 'formlogic/backend/tests/Integration/SuiteSiteDiaryTest.php'
                todo = 'Private CLI trial only. SitePulse needs a supported runtime binding, owner confirmation and UI.'
        lists[bucket].append(key)
        require((BASE / evidence.split('#')[0]).is_file(), f'Missing checkpoint for {key}')
        progress[key] = dict(status=bucket, starts=starts, source=detail['source'], destination=detail['destination'],
                             installedPath=detail['workflow'], evidenceVersions=detail['versions'], publicVersions=versions,
                             mappedFields=detail['supported'], eligibleFields=detail['supported'] if detail['eligible'] else [],
                             revision=detail['descriptorRevision'], limitation=restriction, next=todo,
                             evidence=evidence, tests=detail['tests'], check=command)
        if key in trials:
            trial = trials[key]
            progress[key]['localTrial'] = trial
            progress[key]['decision'] = ('independent' if trial['group'] in INDEPENDENT else
                                         'owner' if trial['scope'] == 'review' else 'lookup')
            progress[key]['trialFields'] = trial['fields']
            progress[key]['fieldsOutsideTrial'] = [field for field in spec['fields'] if field not in trial['fields']]
            require(set(trial['fields']) <= set(spec['fields']), f'Unexpected projection in {key}')
            progress[key]['testGroup'] = verification_groups[key]
            progress[key]['requiresPrivateBuild'] = not trial['publicVersionMatch']
            progress[key]['requiredGates'] = trial_gates(trials[key], ledger[key]['policies'])
            if key in BROWSER_TRIALS:
                browser = BROWSER_TRIALS[key] + '-browser.json'
                result = read(DOC / browser)
                require(result.get('errors') == [] and (result.get('steps') or result.get('verified')), f'Browser evidence for {key}')
                progress[key]['installedBrowserEvidence'] = browser
            progress[key]['installedPath'] = trials[key]['scope']
            progress[key]['evidenceVersions'] = trials[key]['versions']
        if key in private:
            progress[key]['privateTrial'] = private[key]
            progress[key]['testGroup'] = 'privateAuthority'
            progress[key]['trialFields'] = spec['fields']
            progress[key]['fieldsOutsideTrial'] = []
            progress[key]['requiredGates'] = trial_gates(dict(group='release', scope='review'), ledger[key]['policies'])
            progress[key]['requiresPrivateBuild'] = True
            progress[key]['decision'] = 'independent'
            progress[key]['installedPath'] = 'private review'
            progress[key]['evidenceVersions'] = {side: private[key][side+'Version'] for side in ('source','destination')}
            if key in handoffs:
                lookup = key == 'C442'
                gates = ['SUITES_HANDOFF_REVIEW','SUITES_DELIVERY','SUITES_EXTRA_LOOKUPS','SUITES_PRIVATE_LOOKUPS','WORKSPACE_READ']
                if not lookup:
                    gates += ['SUITES_REVIEW_INBOX','WORKSPACE_WRITE','WORKSPACE_EVENTS']
                if 'finance' in ledger[key]['policies']:
                    gates.append('SUITES_FINANCE_REVIEW')
                progress[key].update(testGroup='privateHandoff', requiredGates=gates,
                    installedBrowserEvidence='paired-browser.json#'+key,
                    installedPath='private lookup' if lookup else 'private guest review',
                    decision='read-only' if lookup else 'independent',
                    tests=[*progress[key]['tests'], 'SuiteHandoffTest::testInstalled#'+key])
        if key in ledger:
            progress[key]['mode'] = ledger[key]['mode']
            progress[key]['policies'] = ledger[key]['policies']
    candidate = verify_combined_release(read(DOC / 'release-37.json'))
    site, deployed = site_receipt()
    same_coverage(candidate, deployed)
    published = candidate['pins'] == site['packagePins']
    site_text = (f"The [site receipt](site-14.json) records FormLogic.com build {site['build']} with "
                 + ('these' if published else 'an earlier release of the')
                 + ' packages. Installation and delivery stayed paused.'
                 + ('' if published else ' The present packages have not been deployed yet.'))
    require(not lists['privateVersionRequired'], 'An eligible route was reviewed on other versions than the pinned ones')
    require(set(lists['privateAuthority']) < set(candidate['routes'])
            and set(candidate['routes']) - set(lists['privateAuthority']) <= set(lists['publicVersionMatch']),
            'The release covers other routes than the suite build adds')
    for key, row in candidate['routes'].items():
        item = progress[key]
        require(all(row[k] == item[k] for k in ('source', 'destination')), 'Changed endpoints ' + key)
        item['candidate'] = dict(path=row['path'], evidence='docs/suites/release-37.json#'+key,
                                 sourceVersion=row['sourceVersion'], destinationVersion=row['destinationVersion'],
                                 ownerBrowser='browser' in row, deployed=False)
        item['site'] = dict(build=site['build'], evidence='docs/suites/site-14.json', packagesPublished=published,
                            ownerSetup=site['ownerSetup'], delivery=site['delivery'])
        item['next'] = 'Before customer activation, review membership, app versions and scopes for each installation.'
    denied = lists['noInstalledPath'] + lists['privateAuthority']
    unavailable_proof(denied, args, inbox)
    pending = {}
    for key in denied:
        progress[key]['installedDenialEvidence'] = 'unavailable.json'
    for key in lists['noInstalledPath']:
        pending.setdefault(progress[key]['mode'], []).append(key)
    require(sorted(k for group in ('privateAuthority', 'limitedReview', 'limitedLookup', 'eligibleSubset', 'installedIneligible', 'noInstalledPath')
                   for k in lists[group]) == sorted(ledger), 'Overlapping or unclassified C designs')
    counts = dict(industries=len(suites), starts=len(presets), packages=len(apps), designs=len(progress),
                  usages=sum(len(p['routes']) for p in presets.values()),
                  **{name: len(ids) for name, ids in lists.items()})
    counts['namedReviewer'] = sum(1 for t in trials.values() if t['group'] in INDEPENDENT)
    counts['ownerDecision'] = counts['limitedReview'] - counts['namedReviewer']
    counts['deniedOnReleasedPair'] = len(denied)
    counts['installedSubsetOrTrial'] = len(trials) + counts['eligibleSubset'] + len(private)
    counts['matchingSubsetOrTrial'] = counts['publicVersionMatch'] + counts['publicTrialMatch']
    counts['privateBuildOnly'] = counts['installedSubsetOrTrial'] - counts['matchingSubsetOrTrial']
    counts['pairedGuestReviews'] = sum(item['decisions'] == ['reviewed','rejected'] for item in handoffs.values())
    counts['pairedGuestLookups'] = sum(item['decisions'] == ['lookup'] for item in handoffs.values())
    require(counts['usages'] == 479 and len(ledger) == 450 and len(extensions) == 31, 'Incomplete release')
    p95 = {k: sorted(r[k] for r in proof['starts'].values())[math.ceil(.95 * len(presets))-1]
           for k in ['planMs', 'enqueueWithReplayMs', 'workerAndHomeMs']}
    result = dict(schema=2, denialEvidence='unavailable.json', pendingByMode=pending, trialEvidence='inbox.json', release=hashes, verifiedBaseCommit=proof['baseCommit'], source=proof['source'],
                  test=proof['test'], installationEvidence='verification.json', p95AcrossStarts=p95, counts=counts,
                  guestEvidence='guest.json', browserEvidence='public-browser.json', guestViewports=guests['viewports'],
                  pairedGuestEvidence='handoffs.json', combinedEvidence='release-37.json', siteEvidence='site-14.json',
                  scope='No full contract asserted. Version matches do not measure grants, availability or delivery.',
                  routeLists=lists, suites=suites, apps=apps, presets=presets, routes=progress)
    industries = DOC / 'industries.md'
    lines = industry_report(data, proof, lists)
    if args.check:
        require(industries.exists() and industries.read_text(encoding='utf8') == lines, 'Regenerate the industry report')
    else:
        industries.write_bytes(lines.encode())
    remaining = DOC / 'remaining.md'
    queue = remaining_report(pending, ledger, progress, private, site_text)
    if args.check:
        require(remaining.exists() and remaining.read_text(encoding='utf8') == queue, 'Regenerate remaining.md')
    else:
        remaining.write_bytes(queue.encode('utf8'))
    emit(TRACK, result, args.check)
    print(counts, p95)
    if args.resume:
        if args.resume != 'next':
            key = args.resume.upper()
            require(key in progress, f'Unknown connection {key}')
            print(json.dumps({key: progress[key]}, indent=2, ensure_ascii=False))
            return
        print('Read docs/suites/README.md and route-verification.md. Verify pins before editing.')
        print('FormLogic.com', site['build'], 'has the present packages.' if published else 'has an earlier release of the packages.',
              'See docs/suites/site-14.json for activation status.')
        for mode, keys in sorted(pending.items()):
            print(mode, len(keys), 'remaining.', keys[0], progress[keys[0]]['next'])
        for group in ['privateAuthority', 'installedIneligible', 'privateReviewTrial', 'proposalOnly']:
            if lists[group]:
                key = lists[group][0]
                print(key, progress[key]['limitation'], progress[key]['next'])


if __name__ == '__main__':
    main()
