"""Build the reviewed Strata, Packaging Label and Conference Programme fixes without altering pinned source packs."""
from pathlib import Path
import argparse
import hashlib
import json
import os
import shutil
import subprocess
import zipfile

VIEWS = {
    'FL-052': 'public/src/components/LotDirectoryDecisionView.tsx',
    'FL-096': 'public/src/views/ArtworkWorkbenchView.tsx',
    'FL-195': 'public/src/App.tsx',
}
ROOT = Path(__file__).resolve().parents[2]
VERSION = '1.0.1'


def save(path, obj):
    path.write_bytes((json.dumps(obj, ensure_ascii=False, indent=2) + '\n').encode())


def fix_labels(source):
    before = b'if (!props.activeLabel || !leftRevId || !rightRevId) {'
    after = b'''// The label changes one render before the selection effect resets
    // both controls. Never compare or display revisions of another label.
    if (!props.activeLabel || !activeRevs.some(r => r.id === leftRevId)
        || !activeRevs.some(r => r.id === rightRevId)) {
      setLoadingCompare(false);'''
    if source.count(before) != 1:
        raise ValueError('Review revision selection logic')
    return source.replace(before, after)


def build(apps, staged, out, project):
    view = VIEWS[project]
    pinned = json.loads((ROOT / 'docs/connections/schemas' / (project + '.json')).read_bytes())
    slug = pinned['slug']
    source = apps / project / 'pack'
    pack = staged / project / 'pack'
    file = slug + '.softn'
    meta = json.loads((pack / 'pack.json').read_bytes())
    original = json.loads((source / 'pack.json').read_bytes())
    digest = hashlib.sha256((source / file).read_bytes()).hexdigest()
    if (digest != pinned['archive_sha256'] or digest != original['softnArchiveSha256']
            or meta['slug'] != slug or meta['version'] != '1.0.0'):
        raise ValueError(f'Review changed {project} package before applying the fix')
    work = out / 'projects' / project
    (work / 'pack').mkdir(parents=True)
    with zipfile.ZipFile(source / file) as archive, zipfile.ZipFile(pack / file) as baseline:
        files = {n: archive.read(n) for n in archive.namelist() if not n.endswith('/')}
        if any(baseline.read(n) != b for n, b in files.items() if n.startswith(('backend/', 'public/'))):
            raise ValueError('Staged application already has other changes')
    if project == 'FL-052':
        # The modal captures the selection once. In particular, do not let
        # someone approve without seeing the selected request's shortlist.
        for button in ('btn-record-decision', 'btn-add-action'):
            anchor = f'id="{button}" type="button"'.encode()
            if files[view].count(anchor) != 1:
                raise ValueError('Review request detail action')
            files[view] = files[view].replace(anchor, anchor +
                b' disabled={detailLoading || detail?.request.id !== activeReq.id}')
    elif project == 'FL-096':
        files[view] = fix_labels(files[view])
    elif project == 'FL-195':
        # Choose the initial tab only. The real app keeps its live default
        # and the user can still switch scope in either environment.
        initial = b"const [scope, setScope] = useState<'live' | 'demo'>('live');"
        if files[view].count(initial) != 1:
            raise ValueError('Review conference programme scope')
        files[view] = files[view].replace(initial, b"""const [scope, setScope] = useState<'live' | 'demo'>(() =>
    typeof document !== 'undefined' && document.querySelector('meta[name="formlogic-preview"][content="sandbox"]')
      ? 'demo' : 'live'
  );""")
    files['manifest.json'] = files['manifest.json'].replace(b'"version": "1.0.0"', b'"version": "1.0.1"', 1)
    original['version'] = VERSION
    with zipfile.ZipFile(work / 'pack' / file, 'w', zipfile.ZIP_DEFLATED) as archive:
        for name, data in files.items():
            dst = (work / 'source' / name).resolve()
            if not dst.is_relative_to(work / 'source'):
                raise ValueError('Unexpected archive entry')
            dst.parent.mkdir(parents=True, exist_ok=True)
            dst.write_bytes(data)
            archive.writestr(name, data)
    original['softnArchiveSha256'] = hashlib.sha256((work / 'pack' / file).read_bytes()).hexdigest()
    save(work / 'pack/pack.json', original)
    dest = out / 'staged' / project / 'pack'
    subprocess.run(['node', apps / '_shared/verification/release-057/compile-softn.cjs',
                    out / 'projects', dest, slug], check=True,
                   env={**os.environ, 'FORMLOGIC_UI_DIR': str(ROOT / 'formlogic/ui')})
    install = json.loads((pack / 'install.json').read_bytes())
    meta['version'] = install['packMeta']['version'] = VERSION
    meta['softnArchiveSha256'] = hashlib.sha256((dest / file).read_bytes()).hexdigest()
    save(dest / 'pack.json', meta)
    save(dest / 'install.json', install)
    for preview in pack.glob('preview-*'):
        shutil.copy2(preview, dest / preview.name)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    for opt in ('projects', 'staged', 'out'):
        parser.add_argument('--' + opt, type=Path, required=True)
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=False)
    for code in VIEWS:
        build(args.projects.resolve(), args.staged.resolve(), args.out.resolve(), code)
