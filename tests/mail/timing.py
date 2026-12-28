"""Wall-clock limits of the inbox start view (tests/mail/start.php) on 20,400 synthetic mails and of the load of the views
in the browser (tests/mail/triage_flow.py), alone on the machine: the
full mail run (tests/mail/run.py) under tests/run.py checks the queries of the start view but leaves its time limits to
this suite, which tests/run.py runs afterwards without parallel slots. Runs tests/mail/run.py --timing (without the switch
DEWAWI_MAIL_TIMING) and passes its exit code on unchanged."""
from pathlib import Path
import subprocess
import sys

raise SystemExit(subprocess.run([sys.executable, '-B', str(Path(__file__).resolve().parent/'run.py'), '--timing']).returncode)
