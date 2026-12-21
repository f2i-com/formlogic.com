"""Build a review-only ZIPP PHP guest engine from a pinned local checkout, offline."""
import argparse
from hashlib import sha256
import json
import os
from pathlib import Path
import subprocess
import tarfile

ROOT = Path(__file__).resolve().parents[2]
REVISION = 'b23bfba9d31c5bf7e9259a56fd26bde795ad6e9c'
PATCH_SHA = '9768ca7454bed23edc0ef58fdb1dd7298102947f0791321a5a3084893d40a516'
PATCHED = {
    'Cargo.lock': 'a8ad6e40159a7c4977caf629291240ccf730d21c33d4e6c6db64b71869e88cb2',
    'crates/zipp-vm/Cargo.toml': 'a1809da18b6d32b2924da90f7661add989467f3f87ceca52332102a893111502',
    'crates/zipp-vm/src/lang/php/vm/php_natives.rs': 'cbca037b8708a4c972a1a2da0df9703864bd1a2625dce45c9c51483b327b5bf8',
    'crates/zipp-wasm/Cargo.lock': 'ca6be63d767e92b751c96207405569ad5f573a8a2e9e247a7bb96f1fb8b90594',
    'crates/zipp-wasm/tests/node/check-wasm-memory.cjs': '07a379fa6a156f5a56a5c61d5ff70e6d06e170da85e732b1cc90215cd282c8eb',
}


def build(repository, output):
    repository = repository.resolve(strict=True)
    output = output.resolve()
    if output.parent != ROOT / '.git/workspace':
        raise ValueError('Choose a fresh build folder immediately under .git/workspace')
    patch = Path(__file__).with_name('zipp-php-random.patch').read_bytes().replace(b'\r\n', b'\n')
    if sha256(patch).hexdigest() != PATCH_SHA:
        raise ValueError('Review guest runtime patch before building')
    source = output / 'source'
    target = output / 'target'
    wasm = source / 'crates/zipp-wasm'
    runtime = output / 'run-php'
    output.mkdir(parents=True, exist_ok=False)
    source.mkdir()
    env = {name: value for name, value in os.environ.items()
           if not name.startswith(('GIT_', 'RUSTFLAGS', 'CARGO_ENCODED_RUSTFLAGS'))}
    env.update(GIT_CEILING_DIRECTORIES=str(output), GIT_NO_REPLACE_OBJECTS='1',
               CARGO_TARGET_DIR=str(target), CARGO_NET_OFFLINE='true')

    def run(*command, cwd=wasm, **kwargs):
        subprocess.run(command, env=env, cwd=cwd, check=True, **kwargs)

    # Read the exact committed objects without touching local changes, the index or active branch.
    with (output / 'source.tar').open('wb') as stream:
        run('git', '-c', 'core.autocrlf=false', 'archive', '--format=tar', REVISION, '--',
            'Cargo.toml', 'Cargo.lock', 'crates', 'plugins', cwd=repository, stdout=stream)
    with tarfile.open(output / 'source.tar') as archive:
        archive.extractall(source, filter='data')
    run('git', 'apply', '--no-index', '-', input=patch, cwd=source)
    for path, digest in PATCHED.items():
        if sha256((source / path).read_bytes().replace(b'\r\n', b'\n')).hexdigest() != digest:
            raise ValueError('Unexpected source revision in ' + path)
    run('cargo', 'build', '--locked', '--offline', '--release', '--target', 'wasm32-unknown-unknown',
        '--features', 'php')
    run('wasm-bindgen', '--target', 'web', '--out-dir', runtime, '--remove-name-section',
        '--remove-producers-section', target / 'wasm32-unknown-unknown/release/zipp_wasm.wasm')
    run('node', 'tests/node/check-wasm-memory.cjs', runtime / 'zipp_wasm_bg.wasm')
    digests = {'privatePhpWasm': sha256((runtime / 'zipp_wasm_bg.wasm').read_bytes()).hexdigest(),
               'privatePhpGlue': sha256((runtime / 'zipp_wasm.js').read_bytes()).hexdigest()}
    report = {'disposableOnly': True, 'revision': REVISION, 'patch': PATCH_SHA, 'sha256': digests}
    (output / 'trial.json').write_bytes((json.dumps(report, indent=2) + '\n').encode())
    print(json.dumps(report), flush=True)
    return runtime, digests


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--zipp-source', type=Path, required=True)
    parser.add_argument('--out', type=Path, required=True)
    args = parser.parse_args()
    build(args.zipp_source, args.out)
