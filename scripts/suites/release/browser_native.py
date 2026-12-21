"""Run the release browser checks with an additional native runtime identity guard."""
import argparse
import json
from pathlib import Path

from browser import guarded, check, main
from browser_runtime import sha, tree


def native(host):
    api = guarded(host)
    runtime = api / 'resources/softn-native'
    php = list(runtime.rglob('zipp-php.wasm'))
    check(len(php) == 1, 'Expected a single installed guest PHP runtime')
    digest = sha(php[0])
    source = json.loads((runtime / 'provenance.json').read_bytes())
    check(digest == source['containerEngines']['zipp-php.wasm'], 'Installed PHP runtime differs from its provenance')
    return {'php': digest, 'runtime': tree(api, runtime.rglob('*')), 'guard': sha(Path(__file__))}


def run():
    parser = argparse.ArgumentParser(add_help=False)
    parser.add_argument('--host', type=Path, required=True)
    parser.add_argument('--out', type=Path, required=True)
    args, _ = parser.parse_known_args()
    host = args.host.resolve(strict=True)
    before = native(host)
    result = main()
    if result:
        return result
    check(before == native(host), 'Guest runtime changed during browser checks')
    with (args.out / 'engine.json').open('x', encoding='utf8') as stream:
        json.dump(before, stream, indent=2)
        stream.write('\n')
    return result


if __name__ == '__main__':
    raise SystemExit(run())
