"""Test six earlier routes of three apps that also take part in the handoffs.

Solar cleaning, stable boarding and interior procurement gained handoff tables. Their older lookups keep the named
family, site setting, consent rules and field selection they had before, so run those again on the release host:
--host .git/workspace/rc37 --out .git/workspace/families.xml.
"""
import argparse
import os
from pathlib import Path
import re
import subprocess
import sys
import xml.etree.ElementTree as ET

if not __package__:
    sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from authorities.stage import BACKEND, check, normal, read
from release.browser import guarded, WORKSPACE

CASES = {
    "C035": ("AuthorityLookupTest", 'testLookupLifecycle with data set "C035"'),
    "C174": ("AuthorityLookupTest", 'testLookupLifecycle with data set "C174"'),
    "C184": ("RouteCardsTest", "testOnlyAssignedHorseCommitment"),
    "C187": ("AuthorityLookupTest", 'testLookupLifecycle with data set "C187"'),
    "C280": ("RequestEvidenceTest", 'testRequest with data set "C280"'),
    "C314": ("ServiceProposalTest", "testC314ApprovedSelectionOnlyAndExactWholeUnits"),
}


def run(candidate: Path, out: Path, catalogue: Path) -> None:
    api = guarded(candidate)
    check(WORKSPACE in out.parents and candidate not in out.parents and not out.exists()
          and out.parent.is_dir() and out.suffix == ".xml", "Use a fresh independent JUnit XML path")
    check(WORKSPACE in catalogue.parents and catalogue.is_dir(), "Use the staged candidate catalogue")
    if catalogue != candidate / "catalogue":
        guarded(catalogue.parent)
        check(read(candidate / "candidate-build.json") == read(catalogue.parent / "candidate-build.json"),
              "The copied host must match the catalogue build")
    files = sorted({f"tests/Integration/{name}.php" for name, _ in CASES.values()})
    for file in [*files, "tests/Integration/SpecialistFixture.php", "tests/Integration/RequestWizardChecks.php",
                 "tests/Suites/SuiteConsentFixture.php"]:
        check(normal(api / file) == normal(BACKEND / file), "Unexpected fixture change " + file)
    env = dict(os.environ, FORMLOGIC_TEST_CATALOGUE=str(catalogue), FORMLOGIC_SPECIALIST_PROJECTS="1",
               FORMLOGIC_TEST_INBOX="1", SUITES_OWNER_SETUP="1", SUITES_REVIEW_INBOX="0", SUITES_EXTRA_LOOKUPS="0")
    pattern = "|".join("OnlyAssignedHorseCommitment" if key == "C184" else key for key in CASES)
    cmd = [sys.executable, "-B", "scripts/test-workspace.py", "--projects", str(catalogue), *files, "--",
           "--filter=" + pattern, "--do-not-cache-result", "--fail-on-warning", "--fail-on-skipped",
           "--display-warnings", "--log-junit", str(out)]
    result = subprocess.run(cmd, cwd=candidate, env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    output = result.stdout.decode("utf8", errors="replace")
    print(output, flush=True)
    result.check_returncode()
    check(sorted(re.findall(r"^Inbox proof (C\d{3})\s*$", output, re.M)) == ["C280", "C314"],
          "Missing installed inbox decisions")
    rows = list(ET.parse(out).iter("testcase"))
    actual = {(row.get("class", "").split("\\")[-1], row.get("name")) for row in rows}
    check(len(rows) == len(CASES) and actual == set(CASES.values())
          and all(len(row) == 0 and int(row.get("assertions")) > 0 for row in rows),
          "Incomplete or failed named-family regression")
    print("Installed family checks", *CASES, flush=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--host", type=Path, required=True)
    parser.add_argument("--out", type=Path, required=True)
    parser.add_argument("--catalogue", type=Path, help="Shared read-only catalogue for a matching host copy")
    args = parser.parse_args()
    run(args.host.resolve(strict=True), args.out.resolve(), (args.catalogue or args.host / "catalogue").resolve(strict=True))
