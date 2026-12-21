"""Exercise owner forms against the guarded unified candidate without modifying the candidate."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

HERE = Path(__file__).resolve().parent


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--stage", type=Path, required=True, help="Pinned v3 source trial for prerequisite records")
    parser.add_argument("--candidate", type=Path, required=True, help="Guarded build.py checkout")
    parser.add_argument("--catalogue", type=Path, help="Read-only packs if the isolated host is a separate copy")
    parser.add_argument("--filter", help="Optional PHPUnit case filter")
    args = parser.parse_args()
    candidate = args.candidate.resolve(strict=True)
    backend = candidate / "formlogic/backend"
    stage = args.stage.resolve(strict=True)
    pins = backend / "resources/suites/pack-pins.json"
    catalogue = (args.catalogue or candidate / "catalogue").resolve(strict=True)
    if (not (backend / "config/suite-candidate-guard.php").is_file()
            or (backend / ".env").exists() or not catalogue.is_dir() or not (stage / "guests").is_dir()
            or hashlib.sha256(pins.read_bytes()).hexdigest()
            != json.loads((candidate / "candidate-build.json").read_text(encoding="utf8"))["pins"]):
        parser.error("Use an isolated, pinned build.py host and a verified v3 authority stage")
    env = dict(os.environ, FORMLOGIC_RELEASE_ROOT=str(HERE), FORMLOGIC_AUTHORITY_STAGE=str(stage),
               FORMLOGIC_TEST_INBOX="1", FORMLOGIC_SPECIALIST_PROJECTS="1", FORMLOGIC_TEST_CATALOGUE=str(catalogue),
               SUITES_OWNER_SETUP="1")
    with tempfile.TemporaryDirectory(prefix="fl-authority-") as tmp:
        test = Path(tmp) / "AuthorityWizardTest.php"
        shutil.copyfile(HERE / "authority-wizard.php", test)
        cmd = [sys.executable, "-B", "scripts/test-workspace.py", "--projects", str(catalogue), str(test),
               "--", "--do-not-cache-result", "--fail-on-skipped", "--fail-on-warning", "--display-warnings"]
        if args.filter:
            cmd.append("--filter=" + args.filter)
        return subprocess.run(cmd, cwd=candidate, env=env).returncode


if __name__ == "__main__":
    raise SystemExit(main())
