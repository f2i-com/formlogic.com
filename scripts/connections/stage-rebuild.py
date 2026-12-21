"""Build and verify FL-113 1.0.2 privately, paired with the reviewed FL-111 pilot."""
import argparse
import json
import os
from pathlib import Path
import runpy
import shutil
import subprocess
import zipfile

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]
BACKEND = ROOT / "formlogic/backend"
PROBE = runpy.run_path(str(HERE / "probe-schemas.py"))
LOAD, HASH = PROBE["load"], PROBE["digest"]
VERSION = "1.0.2"


def save(path, value):
    path.write_bytes((json.dumps(value, indent=2, ensure_ascii=False) + "\n").encode())


def check(test, reason):
    if not test:
        raise ValueError(reason)


def patch(path, needle, value):
    data = path.read_bytes()
    check(data.count(needle.encode()) == 1, f"Review {path.name}")
    path.write_bytes(data.replace(needle.encode(), value.encode()))


def build(projects, staged, out):
    check(not out.is_relative_to(projects) and not out.is_relative_to(staged), "Use a new private output path")
    out.mkdir(parents=True, exist_ok=False)
    tools = projects / "_shared"
    expected = ROOT / "docs/connections/schemas/pilot"
    pilot = out / "projects/FL-113"
    src = pilot / "source"
    pack = staged / "FL-113/pack"
    for code in ["FL-111", "FL-113"]:
        inventory = LOAD(expected / (code + ".json"))
        source = staged / code / "pack"
        meta = LOAD(source / "pack.json")
        archive = source / (inventory["slug"] + ".softn")
        check(meta["version"] == inventory["version"] == "1.0.1" and meta["slug"] == inventory["slug"]
              and meta["softnArchive"] == archive.name and HASH(archive.read_bytes()) == inventory["archive_sha256"]
              and HASH((source / "install.json").read_bytes()) == inventory["install_sha256"], "Pilot input drift")
        if code == "FL-111":
            target = out / "staged/FL-111/pack"
            target.mkdir(parents=True)
            for f in source.iterdir():
                if f.name in [archive.name, "pack.json", "install.json"] or f.name.startswith("preview-"):
                    shutil.copy2(f, target / f.name)
    # Verify source bytes against the approved uncompiled app, then apply
    # exactly the business-ID compatibility fix used by stage-mining.py.
    original = LOAD(ROOT / "docs/connections/schemas/FL-113.json")
    base = projects / "FL-113"
    original_pack = base / "pack" / archive.name
    check(HASH(original_pack.read_bytes()) == original["archive_sha256"], "Changed original archive")
    with zipfile.ZipFile(original_pack) as z:
        for name in z.namelist():
            if not name.endswith("/"):
                data = z.read(name)
                target = (src / name).resolve()
                check(target.is_relative_to(src) and (base / "source" / name).read_bytes() == data, "Changed source")
                target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(data)
    repo = src / "backend/src/RebuildRepository.php"
    patch(repo, "bin2hex(random_bytes(8))", "$this->db->scalar('SELECT lower(hex(randomblob(8)))')")
    with zipfile.ZipFile(archive) as z:
        check(all((src / name).read_bytes() == z.read(name) for name in z.namelist()
                  if name.startswith("backend/") and not name.endswith("/")), "Unexpected pilot backend")
    migration = "003_workspace_assessments.sql"
    manifest = LOAD(src / "manifest.json")
    manifest["version"] = VERSION
    database = manifest["databases"][0]
    check(database["schemaVersion"] == 2, "Review prior migrations")
    database["schemaVersion"] = 3
    database["migrations"].append(dict(version=3, file="backend/migrations/" + migration,
                                       description="Add optional component assessment receipts"))
    save(src / "manifest.json", manifest)
    factory = src / "backend/src/AppFactory.php"
    patch(factory, "'/migrations', 2,", "'/migrations', 3,")
    patch(factory, "        // Core & Settings", "        (new WorkspaceAssessment($db, $repo))->register($app);\n\n        // Core & Settings")
    for filename, folder in [(migration, "migrations"), ("WorkspaceAssessment.php", "src")]:
        data = (HERE / "rebuild" / filename).read_bytes().replace(b"\r\n", b"\n")
        (src / "backend" / folder / filename).write_bytes(data)
    frontend = src / "public/src"
    panel = (HERE / "rebuild/FaultCodes.tsx").read_bytes().replace(b"\r\n", b"\n")
    (frontend / "views/FaultCodes.tsx").write_bytes(panel)
    settings = frontend / "views/SettingsView.tsx"
    patch(settings, "import { updateSettings }", "import { FaultCodes } from './FaultCodes';\nimport { updateSettings }")
    patch(settings, "      </form>", "      </form>\n      <FaultCodes />")
    patch(frontend / "api.ts", "export const fetchBootstrap", """export type FaultCode = {code:string;active:number;version:number};
export const listFaultCodes = () => apiJson<FaultCode[]>('GET', '/api/workspace/fault-codes');
export const saveFaultCode = (body: {code:string;active:boolean;version:number}) =>
  apiJson<FaultCode>('POST', '/api/workspace/fault-codes', body);

export const fetchBootstrap""")
    # A completion date entered by the workshop is not an instant. Keep
    # server UTC evidence only for explicitly linked jobs, in the same commit.
    where = "            AuditLog::record($tx, $actor, 'rebuild.complete',"
    patch(repo, where, """            $tx->execute("INSERT INTO workspace_rebuild_completions(rebuild_id,completed_day,recorded_at,version)
                SELECT r.id,r.completed_at,?,r.version FROM rebuilds r JOIN workspace_assessments a ON a.rebuild_id=r.id
                WHERE r.id=? AND r.status='completed' AND r.is_demo=0", [$now,$rebuildId]);
""" + where)
    shutil.copytree(base / "tests", pilot / "tests", ignore=shutil.ignore_patterns("*.sqlite", ".env*", "node_modules"))
    # Only update the two expected schema numbers in this disposable copy.
    fixture = pilot / "tests/acceptance.test.php"
    for description in ("SQLite schema migrated to version", "v1 database upgraded to schema_version"):
        patch(fixture, f"['schema_version'] ?? 0, 2, '{description} 2'", f"['schema_version'] ?? 0, 3, '{description} 3'")
    env = {**os.environ, "FORMLOGIC_BACKEND_DIR": str(BACKEND), "FORMLOGIC_UI_DIR": str(ROOT / "formlogic/ui")}
    subprocess.run(["php", tools / "tools/build-pack.php", "--app-dir", pilot, "--id", "FL-113",
                    "--slug", meta["slug"], "--json"], cwd=pilot, env=env, check=True, stdout=subprocess.DEVNULL)
    subprocess.run(["php", fixture], cwd=pilot, check=True)
    subprocess.run(["node", tools / "verification/release-057/compile-softn.cjs", out / "projects", out / "compiled"],
                   check=True, env=env)
    dest = out / "staged/FL-113/pack"
    dest.mkdir(parents=True)
    for file in pack.glob("preview-*"):
        shutil.copy2(file, dest / file.name)
    install = LOAD(pack / "install.json")
    install["packMeta"]["version"] = meta["version"] = VERSION
    save(dest / "install.json", install)
    result = dest / archive.name
    shutil.copy2(out / "compiled" / archive.name, result)
    meta["softnArchiveSha256"] = HASH(result.read_bytes())
    save(dest / "pack.json", meta)
    with zipfile.ZipFile(result) as z:
        files = {name:z.read(name) for name in z.namelist() if name.startswith("backend/") and not name.endswith("/")}
        check(z.testzip() is None and "backend/src/WorkspaceAssessment.php" in files
              and all((src / k).read_bytes() == v for k, v in files.items()), "Compiler drift")
    pin = dict(slug=meta["slug"], version=VERSION, schema=3, backend=PROBE["fingerprint"](files))
    save(out / "candidate.json", pin)
    print("Compiled FL-113", meta["softnArchiveSha256"], "backend", pin["backend"], flush=True)
    check(LOAD(BACKEND / "resources/workspace/assessment.v1.json") == pin, "Unreviewed backend. Compare candidate.json.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for option in ("projects", "staged", "out"):
        parser.add_argument("--" + option, required=True, type=Path)
    args = parser.parse_args()
    build(args.projects.resolve(strict=True), args.staged.resolve(strict=True), args.out.resolve())
