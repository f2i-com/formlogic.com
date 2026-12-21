"""Verify three disjoint classes of installed checks. Keep customer outcome sign-off separate."""
from collections import defaultdict
from pathlib import Path

from qualify import DOC, HERE, ROOT, read, require, digest
from collect import OUT as GUESTS, verify as verify_guests
from profile import profile

PAIRS = DOC/'operational-pairs.json'
REVIEWS = DOC/'operational-reviews.json'
SCHEDULE = HERE/'schedules/business-scenarios.json'
INDUSTRY = DOC/'installed-scenarios.json'
BROWSER = DOC/'owner-journeys.json'
HOMES = ROOT/'formlogic/ui/scripts/suite-homes-evidence.json'
RC_HOMES = DOC/'rc-homes.json'
PROOF = [RC_HOMES, PAIRS, REVIEWS, SCHEDULE, INDUSTRY, BROWSER, HOMES, GUESTS, HERE/'OperationsTest.php',
         HERE/'pairs.py', HERE/'reviews.py', HERE/'profile.py', HERE/'collect.py', HERE/'proof.py',
         DOC/'suites.env.example']

# The installed journey proves the named part of the scenario only. A reference
# created in an extension does not prove the same business effect in the core.
ROUTES = {
    'S01':['C001'], 'S03':['C039'], 'S04':['C061'], 'S05':['C068'], 'S06':['C051'], 'S07':['C099'],
    'S08':['C108','C109'], 'S09':['C353','C296'], 'S10':['C133','C134','C138','C142'], 'S11':['C144'],
    'S12':[], 'S16':['C209'], 'S19':['C236'], 'S20':['C245'], 'S21':['C254','C259'],
    'S22':['C270','C271','C272','C263','C264','C431','C432'], 'S23':['C281','C293'], 'S25':['C294','C302']
}


def evidence(matrix, inputs, limited, upgraded):
    release = matrix['release']
    engine = release['phpEngine']['zipp-php.wasm']
    pins = matrix['pins']
    browser = read(RC_HOMES)
    files = browser['files']
    require(files['formlogic/backend/resources/suites/pack-pins.json']==pins
            and files['formlogic/backend/resources/softn-native/wasm/container/zipp-php.wasm']==engine
            and files['formlogic/backend/resources/suites/catalogue.v1.json']==inputs['resources/suites/catalogue.v1.json']
            and browser['widths']==[390,1440] and len(browser['verified'])==25
            and browser['counts']['installedAppLaunches']==browser['counts']['ungrantedConnectionUses']==126,
            'Repeat all dashboard checks')
    samples = read(HOMES)
    require(samples['pins']==pins and samples['widths']==[390,1440] and len(samples['verified'])==25
            and len(samples['transitions'])==8,'Incomplete dashboard run')
    require(profile(matrix,'production','S16',[])==(DOC/'suites.env.example').read_text('utf8'),'Refresh paused profile')
    checks = {}
    review = read(REVIEWS)
    require(review['inputs']['release']==inputs and review['inputs']['runner']==digest(HERE/'reviews.py')
            and sum(row['checks'] for row in review['runs'])==548 and all(row['assertions']>0 for row in review['runs']),
            'Recheck combined review groups')
    for run in review['runs']:
        for k in run['routes']:
            require(k not in checks,'Review repeated '+k)
            checks[k]=dict(kind='limited consent test',group=run['group'],file=REVIEWS.name)
    require(set(checks)==set(limited) and len(limited)==380,'Missing consent group')
    pairs = read(PAIRS)
    require(pairs['inputs']['release']==inputs and pairs['inputs']['engine']==engine and len(pairs['contracts'])==33,
            'Recheck installed pairs')
    tests=pairs['inputs']['tests']
    for file in [HERE/'OperationsTest.php',HERE/'pairs.py',HERE.parent/'scenarios/InstalledScenarioFixture.php',
                 ROOT/'formlogic/backend/tests/Integration/SuiteRoutesTest.php']:
        require(tests[file.name]==digest(file),'Repeat pair test '+file.name)
    files={r['file'] for run in pairs['runs'].values() for r in run}
    for k, sources in pairs['contracts'].items():
        require(k not in checks and sources and all(Path(s).name in files for s in sources),'Missing pair proof '+k)
        checks[k]=dict(kind='installed pair regression',classes=sources,file=PAIRS.name)
    ui=read(BROWSER)
    require(ui['viewports']==[390,1440] and ui['screenshots']==156 and set(ui['routes'])==set(upgraded)
            and ui['runtime']['guest']['php']==engine and ui['runtime']['owner']['pins']==ui['runtime']['legacy']['pins']==pins,
            'Repeat installed browser sessions')
    for k, proof in ui['routes'].items():
        require(k not in checks and k in matrix['selections'][proof['selection']]['routes'],'Browser case mismatch '+k)
        for end in ('source','destination'):
            app=matrix['connections'][k][end]
            require(proof[end]['app']==app and proof[end]['archive']==release['models'][app]['archive']
                    and proof[end]['version']==release['models'][app]['version'],'Browser version drift '+k)
        checks[k]=dict(kind='installed owner browser',selection=proof['selection'],outcome=proof['outcome'],file=BROWSER.name)
    require(set(checks)==set(matrix['connections']),'Missing contract proof')
    for k, r in matrix['connections'].items():
        r['verification']['operationScope']=checks[k]
        r['remaining']='Verify the complete industry outcome and all recovery cases in each requested selection.'
    for u in matrix['usages']:
        proof=checks[u['connectionId']]
        u['ownerBrowser']=proof.get('selection')==u['selectionId']
    scenario=read(INDUSTRY)
    schedule=read(SCHEDULE)['site14WithCandidateEngine']
    require(scenario['runtime']['pins']==schedule['pins']==pins and schedule['engine']==engine
            and scenario['runtime']['guestRuntime']==schedule['guestRuntime']==ui['runtime']['guest']['runtime'],
            'Mixed guest runtime')
    for run in (scenario['runtime'],schedule):
        for code, app in run['archives'].items():
            require(all(release['models'][code][k]==app[k] for k in ('version','archive')), 'Guest mismatch '+code)
    by_suite=defaultdict(list)
    for sid, run in scenario['tests'].items():
        by_suite[sid].append(dict(test=run['test'],assertions=run['assertions'],file=INDUSTRY.name,routes=ROUTES[sid]))
    for test, run in schedule['tests'].items():
        by_suite[run['suite']].append(dict(test=test,assertions=run['assertions'],file=SCHEDULE.name,routes=run['routeIds']))
    for test in pairs['runs']['business']+pairs['runs']['suite']:
        name=test['test']
        sid={'testHireUsesExistingRegisterWithoutSerialOrAutomaticRepair':'S01',
             'testSalonCancellationCannotOverrideAnIndependentRental':'S16',
             'testOwnerReviewCurrentMappingsAndRecovery':'S12'}.get(name,name[4:7] if name.startswith('testS0') or name.startswith('testS11') else '')
        if not sid: continue
        routes=matrix['selections'][sid]['routes'] if sid=='S12' else ROUTES[sid]
        if name=='testS11OneReviewedBinThroughPickedOrderAndBookedDispatch':
            routes=['C364','C144','C358','C360']
        by_suite[sid].append(dict(test=name,assertions=test['assertions'],file=PAIRS.name,routes=routes))
    require(len(by_suite['S11'])==2 and set(by_suite)==set(matrix['suites']), 'Missing industry probe')
    for sid,suite in matrix['suites'].items():
        require(sorted(matrix['selections'][sid]['apps'])==sorted(samples['verified'][sid]['opened']),
                'Dashboard package list drift '+sid)
        suite['installedTests']=by_suite[sid]
        result=browser['verified'][sid]
        require(sorted(result['opened'])==sorted(matrix['selections'][sid]['apps'])
                and sorted(result['connections'])==sorted(matrix['selections'][sid]['routes']),
                'Dashboard routes or app list drifted')
        suite['dashboard']='desktop and mobile on corrected engine. Selection restore covered on previous engine.'
        suite['browserMs']=dict(zip(browser['timingColumnsMs'],result['timingMs']))
        suite['status']='partial business evidence'
        tested={route for test in by_suite[sid] for route in test['routes']}
        core=set(matrix['selections'][sid]['routes'])
        require(tested<=core,'Non-core test attribution '+sid)
        suite['additionalCoreJourneys']=sorted(core-tested)
        for u in matrix['usages']:
            if u['suiteId']==sid:
                u['inInstalledScenario']=u['selectionId']==sid and u['connectionId'] in tested
    matrix['evidenceBoundaries'] = dict(
        contract='450 distinct scoped checks. A paired test can cover multiple selections with identical contracts.',
        scenario='A marked use participated in the named installed scenario. Manual actions and review-only receipts stay separate.',
        customer='Full operational readiness requires every advertised outcome and recovery on the exact release.')
    issues={
        'C157':'Only a linked completion is reviewable. The shift owner still controls closure. Qualify supervisor authority separately.',
        'C168':'Only a verified standby and eligible unpaid claim can be reviewed. No payment follows from a decision.',
        'C215':'The roster role currently requires the literal certification flag 1. Check it before any staffing decision.',
        'C220':'FL-169 1.0.2 leaves a certified registration enrolled. Qualify the 1.0.3 correction on a separate build before enabling this path.',
    }
    for code,issue in issues.items():
        matrix['connections'][code]['remaining']=issue+' '+matrix['connections'][code]['remaining']
        for use in matrix['usages']:
            if use['connectionId']==code:
                matrix['suites'][use['suiteId']].setdefault('cautions',{})[code]=issue
    verify_guests(read(GUESTS),release)
    return matrix
