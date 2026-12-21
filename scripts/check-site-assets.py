"""Verify the exact spelling of every generated asset in a Linux server inventory."""
import argparse
from pathlib import Path


def verify(assets: Path, listing: Path):
    current = {file.relative_to(assets).as_posix() for file in assets.rglob('*') if file.is_file()}
    if not current or not any(name.endswith('.js') for name in current):
        raise ValueError('Expected built UI assets')
    published = set(listing.read_text(encoding='utf-8-sig').splitlines())
    spelling = {path.casefold(): path for path in published}
    missing = sorted(current - published)
    if missing:
        for name in missing:
            previous = spelling.get(name.casefold())
            print(f'Missing {name}' + (f' (server has {previous})' if previous else ''))
        raise SystemExit(1)
    print(f'All {len(current)} asset paths matched exactly')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('assets', type=Path)
    parser.add_argument('listing', type=Path)
    args = parser.parse_args()
    verify(args.assets, args.listing)
