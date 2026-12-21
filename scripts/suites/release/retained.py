"""Recheck prior workflows touched by the five new owner-release source packages."""
import argparse
import os
from pathlib import Path
import subprocess
import sys

from browser import guarded, WORKSPACE
from evidence import EARLIER, tests, require


def run(host,out):
    guarded(host)
    require(WORKSPACE in out.parents and host not in out.parents and not out.exists(),'Fresh independent evidence file required')
    catalogue=host/'catalogue'
    env=dict(os.environ,FORMLOGIC_TEST_CATALOGUE=str(catalogue),FORMLOGIC_SPECIALIST_PROJECTS='1',FORMLOGIC_TEST_INBOX='1',
             SUITES_OWNER_SETUP='1',FORMLOGIC_SUITE_COMBINED='1',SUITES_REVIEW_INBOX='0',SUITES_EXTRA_LOOKUPS='0')
    files=['SuiteScheduleReviewTest','SuiteMediaReviewTest','SuiteReleaseReviewTest','MaterialsEvidenceTest']
    subprocess.run([sys.executable,'-B','scripts/test-workspace.py','--projects',catalogue,
                    *['tests/Integration/'+name+'.php' for name in files],'--','--filter='+'|'.join(sorted(EARLIER)),
                    '--fail-on-warning','--fail-on-skipped','--log-junit',out],env=env,cwd=host,check=True)
    rows=tests(out)
    require(len(rows)==8 and all(any(key in name for name in rows) for key in EARLIER),'Incomplete retained tests')


if __name__=='__main__':
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('--host',type=Path,required=True)
    p.add_argument('--out',type=Path,required=True)
    args=p.parse_args()
    run(args.host.resolve(strict=True),args.out.resolve())
