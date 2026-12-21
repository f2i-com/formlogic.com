"""Digest guarded browser runtime inputs. Never read credentials, logs or records."""
import hashlib
import json
from pathlib import Path

HERE = Path(__file__).resolve().parent


def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def tree(base, files):
    index = sorted((path.relative_to(base).as_posix(), sha(path)) for path in files if path.is_file())
    if not index:
        raise ValueError('Missing browser input')
    return hashlib.sha256(json.dumps(index, separators=(',', ':')).encode()).hexdigest()


def stamp(host, dist, legacy=False):
    api = host / 'formlogic/backend'
    driver = [HERE / name for name in (
        'browser.py', 'owner-browser.cjs', 'mapping-browser.cjs',
        'authority-fixtures.php',
        'authority-chain.php', 'browser_runtime.py', '002_setup.sql', '../handoffs/001_grants.sql',
        '../handoffs/fixtures/Rows.php', '../../test-workspace.py')]
    if legacy:
        driver.extend([HERE / 'LegacyBrowserTest.php', HERE / 'legacy-browser.cjs'])
    else:
        driver.append(HERE / 'SuiteSetupTest.php')
    public = [dist / 'index.html', *sorted((dist / 'assets').glob('*.js')), *sorted((dist / 'assets').glob('*.css'))]
    server = [api / 'composer.lock', api / 'public/index.php', api / 'config/suite-candidate-guard.php',
              api / 'tests/Integration/SpecialistFixture.php', api / 'tests/Integration/SuiteReviewerFixture.php',
              *sorted((api / 'src').rglob('*.php')), *sorted((api / 'resources/suites').glob('*.json')),
              *sorted((api / 'resources/workspace').rglob('*.json'))]
    if not any(p.suffix == '.js' for p in public) or not all(p.is_file() for p in driver + public + server):
        raise ValueError('Missing browser runtime inputs')
    return {
        'drivers': tree(HERE, driver),
        'host': tree(api, server),
        'ui': tree(dist, public),
        'pins': sha(api / 'resources/suites/pack-pins.json'),
        'catalogue': sha(api / 'resources/suites/catalogue.v1.json'),
    }
