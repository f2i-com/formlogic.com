"""Build the PHP guest engine in a fresh guarded checkout. Never modify the accepted runtime."""
import argparse
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import zipfile

from course_candidate import WORK, check, copy_host, encoded, normal, read, sha

HERE = Path(__file__).resolve().parent
REVISION = 'b23bfba9d31c5bf7e9259a56fd26bde795ad6e9c'
ORIGINAL = {'zipp-php.wasm': 'fcba5eb49474c95387080fadc18d40a52a69a939b930941e2f1e4a8fd418cef3',
            'zipp-php.glue.js': 'd222026e14678adf62c204c53e48746c5e424f82634a016ccf025ff725af2e62'}
PARAMETERS = ['-C', 'link-arg=--max-memory=268435456', '-C', 'link-arg=-zstack-size=16777216']


def run(*command, **kwargs):
    subprocess.run(list(command), check=True, **kwargs)


def build(repo, work, offline):
    check(subprocess.check_output(['rustc', '--version']).startswith(b'rustc 1.92.0 '), 'Use Rust 1.92.0')
    check(subprocess.check_output(['wasm-bindgen', '--version']).strip() == b'wasm-bindgen 0.2.126', 'Use wasm-bindgen 0.2.126')
    # An immutable commit, independent of uncommitted work in the source checkout.
    run('git', '-C', repo, '-c', 'core.autocrlf=false', 'archive', '--format=zip',
        '--output='+str(work / 'source.zip'), REVISION, 'crates', 'Cargo.lock', 'Cargo.toml', 'LICENSE-APACHE')
    with zipfile.ZipFile(work / 'source.zip') as archive:
        archive.extractall(work)
    patch = normal(HERE / 'guest-php.patch')
    run('git', 'apply', '--whitespace=error', '-', cwd=work, input=patch)
    crate = work / 'crates/zipp-wasm'
    locked = ['--locked'] + (['--offline'] if offline else [])
    run('cargo', 'fetch', *locked, '--target', 'wasm32-unknown-unknown', cwd=crate)
    registry = Path(os.environ.get('CARGO_HOME', Path.home() / '.cargo')) / 'registry/src'
    flags = PARAMETERS + ['--remap-path-prefix='+str(work)+'=/zipp']
    flags += ['--remap-path-prefix='+str(prefix)+'=/registry' for prefix in sorted(registry.iterdir()) if prefix.is_dir()]
    env = dict(os.environ, CARGO_ENCODED_RUSTFLAGS='\x1f'.join(flags))
    run('cargo', 'build', *locked, '--profile', 'release', '--target', 'wasm32-unknown-unknown', '--features', 'php',
        '--jobs', '3', '--target-dir', work / 'target', cwd=crate, env=env)
    blob = work / 'target/wasm32-unknown-unknown/release/zipp_wasm.wasm'
    run('wasm-bindgen', '--target', 'web', '--out-dir', work / 'glue', '--remove-name-section',
        '--remove-producers-section', blob)
    payload = {'zipp-php.wasm': (work / 'glue/zipp_wasm_bg.wasm').read_bytes(),
               'zipp-php.glue.js': (work / 'glue/zipp_wasm.js').read_bytes()}
    check(b'getRandomValues' in payload['zipp-php.glue.js'], 'Missing host integration')
    probe = normal(crate / 'tests/node/check-wasm-memory.cjs').replace(b'1073741824 / 65536', b'268435456 / 65536')
    # Permit only the new Web Crypto import in addition to the pinned sandbox surface.
    probe = probe.replace(b'expectedImportStems.sort();',
        b'expectedImportStems.push("__wbg_getRandomValues"); expectedImportStems.sort();')
    (work / 'check.cjs').write_bytes(probe)
    run('node', work / 'check.cjs', work / 'glue/zipp_wasm_bg.wasm')
    return payload, dict(revision=REVISION, patch=sha(patch), lock=sha(normal(crate / 'Cargo.lock')),
                         rust='1.92.0', wasmBindgen='0.2.126', memoryPages=4096, original=ORIGINAL)


def stage(host, out, payload, details):
    native = Path('formlogic/backend/resources/softn-native')
    manifest = read(host / native / 'provenance.json')
    check(manifest['zipp']['revision'] == REVISION, 'Review new source revision')
    for file, original in ORIGINAL.items():
        check(manifest['containerEngines'][file] == sha((host / native / 'wasm/container' / file).read_bytes())
              == original, 'Unexpected source engine')
    copy_host(host, out)
    for name in ['candidate-build.json', 'capabilities.json']:
        shutil.copy2(host / name, out / name)
    for file, raw in payload.items():
        (out / native / 'wasm/container' / file).write_bytes(raw)
        manifest['containerEngines'][file] = sha(raw)
    manifest['localPhpBuild'] = details
    (out / native / 'provenance.json').write_bytes(encoded(manifest))
    run('node', HERE / 'engine-check.mjs', out)
    print(json.dumps({k:sha(v) for k,v in payload.items()}))


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--host', required=True, type=Path)
    cli.add_argument('--out', required=True, type=Path)
    cli.add_argument('--zipp', required=True, type=Path)
    cli.add_argument('--offline', action='store_true')
    args = cli.parse_args()
    with tempfile.TemporaryDirectory(prefix='php-guest-', dir=WORK) as tmp:
        payload, details = build(args.zipp.resolve(strict=True), Path(tmp), args.offline)
        stage(args.host.resolve(strict=True), args.out.resolve(), payload, details)


if __name__ == '__main__':
    main()
