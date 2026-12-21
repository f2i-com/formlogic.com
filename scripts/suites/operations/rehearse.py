"""Verify an offline package and rehearse the staged API and worker with synthetic MySQL and SQLite stores."""
import argparse
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import zipfile
from bundle import ROOT, SCRATCH, inspect_archive, require, sha, read

GUARDED = {'bin/suite-migrate.php', 'bin/suite-report.php', 'bin/suite-worker.php',
           'public/index.php', 'src/Services/Suites/SuitePackage.php'}


def rehearse(archive, host):
    require(SCRATCH in archive.parents and SCRATCH in host.parents, 'Run from an isolated checkout')
    api = host/'formlogic/backend'
    require(not (api/'.env').exists() and (api/'config/suite-candidate-guard.php').is_file(),
            'Use a qualified guarded test host')
    inspect_archive(archive)
    with tempfile.TemporaryDirectory(prefix='staging-',dir=SCRATCH) as temp, zipfile.ZipFile(archive) as z:
        root = Path(temp).resolve()
        stage = root/'formlogic/backend'
        found = set()
        manifest = json.loads(z.read('manifest.json'))
        marker = read(host/'candidate-build.json')
        require(marker['pins']==manifest['pins'], 'Package and dependency template differ')
        for key, expected in manifest['files'].items():
            raw = z.read(key)
            require(sha(raw)==expected, 'File changed '+key)
            if key.startswith('api/'):
                rel = key[4:]
                dest = stage/rel
                if rel in GUARDED:
                    # Only add the test harness. The original installed source must otherwise match byte for byte.
                    copy = (api/rel).read_bytes().replace(b'\r\n',b'\n')
                    levels = ',3' if rel.startswith('src/') else ''
                    marker_line = ("require_once dirname(__DIR__"+levels+").'/config/suite-candidate-guard.php';\n").encode()
                    require(copy.count(marker_line)==1 and copy.replace(marker_line,b'')==raw.replace(b'\r\n',b'\n'),
                            'Reviewed source mismatch '+rel)
                    raw = copy
                    found.add(rel)
            else:
                dest = root/key
            require(dest.resolve().is_relative_to(root) and not dest.exists(), 'Ambiguous path '+key)
            dest.parent.mkdir(exist_ok=True,parents=True)
            dest.write_bytes(raw)
            if key.endswith('/softn-runner-linux-x86_64'):
                dest.chmod(0o700)
        require(found==GUARDED and not (stage/'.env').exists(), 'Incomplete isolation')
        shutil.copyfile(api/'config/suite-candidate-guard.php', stage/'config/suite-candidate-guard.php')
        shutil.copyfile(host/'candidate-build.json', root/'candidate-build.json')
        require((stage/'composer.lock').read_bytes().replace(b'\r\n',b'\n') ==
                (api/'composer.lock').read_bytes().replace(b'\r\n',b'\n'), 'Dependency mismatch')
        shutil.copytree(api/'vendor',stage/'vendor',copy_function=os.link)
        require((root/'public/index.html').is_file() and (root/'catalogue/.formlogic-index.json').is_file(), 'Incomplete package')
        subprocess.run([sys.executable,'-B',ROOT/'scripts/suites/worker-rehearsal.py','--host',root],check=True)
        print('Passed isolated package rehearsal',sha(archive.read_bytes()))


if __name__ == '__main__':
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--archive', required=True, type=Path)
    cli.add_argument('--host', required=True, type=Path)
    args = cli.parse_args()
    rehearse(args.archive.resolve(strict=True),args.host.resolve(strict=True))
