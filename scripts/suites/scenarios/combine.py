"""Verify partial installed-scenario receipts against one guarded build before joining them."""
import argparse
import json
from math import isfinite
from pathlib import Path

from run import CASES, WORKSPACE, check, stamp


def combine(host, batches):
    results = {}
    for batch in batches:
        receipt = json.loads(batch.read_bytes())
        tests = receipt['tests']
        check(tests and not set(results).intersection(tests) and set(tests).issubset(CASES),
              'Empty, duplicate or unknown test batch')
        check(receipt['runtime'] == stamp(host, tests), 'Obsolete scenario or guarded release input')
        for key, entry in tests.items():
            check(set(entry) == {'test','assertions','seconds'} and entry['test'] == CASES[key]
                  and type(entry['assertions']) is int and entry['assertions'] > 0
                  and type(entry['seconds']) in (int, float) and isfinite(entry['seconds']) and entry['seconds'] > 0,
                  'Invalid scenario receipt for ' + key)
            results[key] = entry
    check(set(results) == set(CASES), 'Missing installed scenarios')
    return {'runtime': stamp(host, CASES), 'tests': dict(sorted(results.items()))}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--host', type=Path, required=True)
    parser.add_argument('--out', type=Path, required=True)
    parser.add_argument('receipts', nargs='+', type=Path)
    args = parser.parse_args()
    host = args.host.resolve(strict=True)
    out = args.out.resolve()
    check(WORKSPACE in out.parents and host not in out.parents and not out.exists(), 'Select fresh scratch output')
    combined = combine(host, args.receipts)
    with out.open('x', encoding='utf8') as file:
        json.dump(combined, file, indent=2)
        file.write('\n')


if __name__ == '__main__':
    main()
