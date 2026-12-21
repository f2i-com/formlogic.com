"""Rebuild the six reviewed pilot projects into a NEW private directory.

Does not edit source, installed data, live catalogues or the host trust list.
Requires approved projects plus their existing build-pack and release compiler.
"""
import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
from time import perf_counter
import zipfile

ROOT = Path(__file__).resolve().parents[1]
BE = ROOT / "formlogic/backend"
PILOTS = {111:"Handover",112:"Quarry",113:"Rebuild",115:"Stockpile",116:"HaulRoad",117:"Standby"}
VERSION = "1.0.1"


def load(path):
    return json.loads(path.read_text(encoding="utf-8-sig"))


def save(path, data):
    path.write_bytes((json.dumps(data, ensure_ascii=False, indent=4)+"\n").encode())


def update(source, search, replacement, count=1):
    data = source.read_bytes()
    if data.count(search.encode()) != count:
        raise ValueError(f"Unrecognised source {source.name}, review the recipe")
    source.write_bytes(data.replace(search.encode(), replacement.encode()))


def prepare(source, out, code, builder, env):
    project = f"FL-{code}"
    app = source/project
    dest = out/project
    meta = load(app/"pack/pack.json")
    slug = meta["slug"]
    expected = load(BE/"resources/workspace/mining.v1.json")["apps"].values()
    if slug not in expected or not slug.startswith(f"fl-{code}-") or meta["softnArchive"] != slug+".softn":
        raise ValueError("Unexpected pilot identity")
    for directory in ("source","tests"):
        shutil.copytree(app/directory,dest/directory,ignore=shutil.ignore_patterns("node_modules",".env","*.sqlite",".git"))
    src = dest/"source"
    manifest = load(src/"manifest.json")
    if manifest["version"] != "1.0.0" or manifest["id"] != slug:
        raise ValueError("Re-review pack version")
    manifest["version"] = VERSION
    save(src/"manifest.json", manifest)
    repo = src/"backend/src"/(PILOTS[code]+"Repository.php")
    # Only business record primary keys. Keep each existing prefix, length, and
    # uniqueness constraint. No changes to tokens, user data or request receipts.
    if code == 115:
        support = src/"backend/src/Support.php"
        update(support, "function newId(string $prefix)", "function newId(Db $db, string $prefix)")
        update(support, "bin2hex(random_bytes(6))", "$db->scalar('SELECT lower(hex(randomblob(6)))')")
        update(repo, "Support::newId(", "Support::newId($this->db, ", 5)
    else:
        update(repo, "bin2hex(random_bytes(8))", "$this->db->scalar('SELECT lower(hex(randomblob(8)))')")
    subprocess.run(["php",builder,"--app-dir",dest,"--id",project,"--slug",slug,"--json"],
                   cwd=dest,env=env,check=True,stdout=subprocess.DEVNULL)
    pack = dest/"pack"
    archive = pack/meta["softnArchive"]
    with zipfile.ZipFile(archive) as z:
        if z.testzip() or z.read(repo.relative_to(src).as_posix()) != repo.read_bytes():
            raise ValueError("Source mismatch")
    # Keep reviewed, customised companion forms. No table or binding changes.
    install = load(app/"pack/install.json")
    if install["packMeta"]["id"] != slug:
        raise ValueError("Unexpected form metadata")
    install["packMeta"]["version"] = meta["version"] = VERSION
    save(pack/"install.json",install)
    meta["softnArchiveSha256"] = hashlib.sha256(archive.read_bytes()).hexdigest()
    save(pack/"pack.json",meta)
    for image in (app/"pack").glob("preview-*"):
        shutil.copy2(image,pack/image.name)
    subprocess.run(["php",dest/"tests/acceptance.test.php"],cwd=dest,check=True,stdout=subprocess.DEVNULL)
    print(project,slug,"domain passed",flush=True)


def write_report(out, hashes, times, started):
    """Report this private revision separately from the source catalogue."""
    profiles = load(BE/"resources/catalogue-profiles.json")
    rows = []
    for code in PILOTS:
        project = f"FL-{code}"
        meta = load(out/"staged"/project/"pack/pack.json")
        slug = meta["slug"]
        fixture = out/"projects"/project/"tests/acceptance.test.php"
        rows.append(dict(
            slug=slug, source="private rebuild", version=meta["version"],
            archive_sha256=meta["softnArchiveSha256"], backend_sha256=hashes[slug],
            category=meta["category"], profile=profiles[slug], mode="staging",
            operation="build, PHP acceptance, compilation, archive comparison and reviewed backend hash",
            outcome="passed", failure_reason=None, build_and_acceptance_s=times[code],
            fixture_sha256=hashlib.sha256(fixture.read_bytes()).hexdigest(),
            evidence=f"projects/{project}/tests/acceptance.test.php"
        ))
    if len(hashes) != len(PILOTS):
        raise ValueError("Incomplete pilot inventory")
    revision = hashlib.sha256("".join(r["archive_sha256"] for r in rows).encode()).hexdigest()[:16]
    report = out/"qualification"
    report.mkdir()
    elapsed = round(perf_counter()-started, 3)
    save(report/"matrix.json", dict(run_id=revision, duration_s=elapsed, rows=rows))
    lines = [
        f"# Private pilot rebuild {revision}", "",
        f"The complete batch took {elapsed} s including shared compilation. Individual times cover build and PHP acceptance.",
        "The [JSON](matrix.json) includes exact hashes and fixture paths relative to the private output directory.",
        "The staging result covers compilation, archive comparison and reviewed backend fingerprints. It excludes rollout and installation modes.", "",
        "| App | Version | Profile | Seconds | Staging |", "| --- | --- | --- | ---: | --- |",
    ]
    for r in rows:
        lines.append(f"| {r['slug']} | {r['version']} | {r['profile']} | {r['build_and_acceptance_s']} | {r['outcome']} |")
    (report/"matrix.md").write_bytes(("\n".join(lines)+"\n").encode())


def main():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument("--projects",required=True,type=Path)
    p.add_argument("--out",required=True,type=Path)
    args=p.parse_args()
    source=args.projects.resolve(strict=True)
    out=args.out.resolve()
    if out.is_relative_to(source):
        p.error("Build outside the source tree")
    tools=source/"_shared"
    builder=(tools/"tools/build-pack.php").resolve(strict=True)
    compiler=(tools/"verification/release-057/compile-softn.cjs").resolve(strict=True)
    out.mkdir(parents=True,exist_ok=False)
    env={**os.environ,"FORMLOGIC_BACKEND_DIR":str(BE),"FORMLOGIC_UI_DIR":str(ROOT/"formlogic/ui")}
    started = perf_counter()
    times = {}
    for code in PILOTS:
        before = perf_counter()
        prepare(source,out/"projects",code,builder,env)
        times[code] = round(perf_counter()-before, 3)
    subprocess.run(["node",compiler,out/"projects",out/"compiled"],env=env,check=True)
    hashes={}
    for project in sorted((out/"projects").iterdir()):
        pack=project/"pack"
        meta=load(pack/"pack.json")
        name=meta["softnArchive"]
        target=out/"staged"/project.name/"pack"
        target.mkdir(parents=True)
        for f in pack.iterdir():
            if f.name=="install.json" or f.name.startswith("preview-"):
                shutil.copy2(f,target/f.name)
        shutil.copy2(out/"compiled"/name,target/name)
        meta["softnArchiveSha256"]=hashlib.sha256((target/name).read_bytes()).hexdigest()
        save(target/"pack.json",meta)
        with zipfile.ZipFile(pack/name) as a,zipfile.ZipFile(target/name) as b:
            if b.testzip() or any(a.read(f)!=b.read(f) for f in a.namelist() if f!="manifest.json"):
                raise ValueError("Compiled backend mismatch")
        check=r"""require 'vendor/autoload.php';
        $files=FormLogic\Services\NativeAppService::extractProjectFromArchive($argv[1])['files'];
        $backend=array_filter($files,static fn($k)=>str_starts_with($k,'backend/'),ARRAY_FILTER_USE_KEY);
        ksort($backend); echo hash('sha256',json_encode($backend,JSON_THROW_ON_ERROR));"""
        hashes[meta["slug"]]=subprocess.check_output(["php","-r",check,target/name],cwd=BE,text=True)
    save(out/"candidate-backends.json",hashes)
    if hashes != load(BE/"resources/workspace/reviewed-backends.json"):
        raise SystemExit("Unreviewed backend changes. Do not activate links. Check source diff and candidate-backends.json.")
    write_report(out, hashes, times, started)
    print("Verified all six backend fingerprints.")


if __name__ == "__main__":
    main()
