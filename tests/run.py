#!/usr/bin/env python3
"""Run one test suite in an isolated copy under the shared test lock, clean up what the run started and measure it.

    python3 -B tests/run.py [--commit REV | --in COPY] [--timeout SEC] [--pilot] [--priority P] [--report FILE] [--keep] -- python3 -B tests/x/y.py ARGS
    python3 -B tests/run.py [--commit REV | --in COPY] [--pilot] [--priority P] --steps FILE
    python3 -B tests/run.py --queue | --summary [YYYY-MM-DD]

The runner (see tests/README.md):
- clones REV (default HEAD) of the shared checkout into its own run directory /tmp/dewawi-run-*, or uses COPY;
- waits in the queue dewawi-tests-queue.json by --priority (acceptance, fix, focus, normal) and arrival, then takes
  dewawi-tests.lock exclusively, as `flock` does, or with --pilot shared together with one of the slot locks;
  --queue shows the queue;
- starts the suite in its own process session and stops it at the time limit with SIGINT, then SIGTERM, then SIGKILL;
- starts chromium and chromedriver with TMPDIR inside the run directory, unless the suite set one for them, so their
  profile and scoped directories go away with it; the suite itself keeps the system TMPDIR, as its isolation checks
  expect /tmp/dewawi-*;
- afterwards stops every process the run started that is still alive and removes the run directory and the /tmp/dewawi-*
  directories that did not exist before the run and that its own processes named on their command line;
- reports wall time, lock wait, peak memory (PSS) and process count of the run, bytes written and peak disk use, and the
  lowest available memory and free /tmp space of the machine during the run; every run that held the lock is also
  appended to dewawi-test-runs.jsonl in the Git directory, which --summary evaluates;
- rates the run: PASS only with exit 0, at least one PASS line or a closing format of tests/README.md that reports a
  complete pass (`OK (N checks)`, unittest's `OK`, a closing JSON object with "status": "passed"), and no SKIP line
  or skipped unittest test. FAIL keeps the suite's exit code;
  SKIP (77), NO-PASS (78), TIMEOUT (124) and INTERRUPTED (130) are never a pass; a command that cannot start is a FAIL
  (126), found before the lock is taken. --pilot refuses the serial suites of tests/README.md with exit code 2;
- with --steps runs the commands of FILE one after another under one ticket (chain).
"""
import argparse
import ctypes
import fcntl
import hashlib
import json
import os
import re
import resource
import shlex
import shutil
import signal
import subprocess
import sys
import tempfile
import threading
import time
from pathlib import Path

TMP = Path('/tmp')
RUN_LOG = 'dewawi-test-runs.jsonl'
REUSE_LOG = 'dewawi-test-reused.jsonl'
# Suites that measure times or concurrency; they run only under the ordinary, exclusive lock (tests/README.md).
SERIAL = ('tests/security/auth-http.py', 'tests/security/tenant-access-http.py', 'tests/security/csrf-http.py',
          'tests/security/session-http.py', 'tests/security/route-canonical-http.py', 'tests/items/technical-data.py',
          'tests/translations/acceptance-suites.py',  # runs session-http.py and tenant-access-http.py
          'tests/mail/timing.py',  # the wall-clock limits of tests/mail/start.php, until the start view has a safe margin
          'tests/admin/update-database.py')  # run directly, it starts update-worker.py --database-only
# Variants of a suite that hold a wall-clock limit while its other variants may run in a slot: update-database-plan.py
# executes the whole catalog through the CLI with a fixed limit of 15 s.
SERIAL_VARIANTS = {'tests/admin/update-worker.py': '--database-only'}
# A slot run of the mail suite leaves its wall-clock limits to the serial timing suite, which the runner then starts
# itself in the same copy (tests/README.md); the call fails unless both pass.
MAIL_SUITE, MAIL_TIMING = 'tests/mail/run.py', ['python3', '-B', 'tests/mail/timing.py']
# A passing result is taken over for an identical fingerprint for at most a week and never across a year (tests/README.md).
REUSE_S = 7 * 24 * 3600
# Suites that read inputs outside the copy are never taken over, and only a script of the copy started by its interpreter is.
NO_REUSE = ('tests/security/repo-data.py',)
INTERPRETERS, INTERPRETER_FLAGS = ('python3', 'php'), ('-B', '-I', '-u', '-n')
# Further variables that change how PHP, Python and the browser run; the fingerprint keeps their values.
TOOL_ENVIRONMENT = ('PHPRC', 'PHP_INI_SCAN_DIR', 'PYTHONPATH', 'PLAYWRIGHT_BROWSERS_PATH', 'TMPDIR')
OWN_DIR = re.compile(r'/tmp/(dewawi-[A-Za-z0-9._-]+)')
# Variables that change what a suite tests; the run log keeps their values. Of the other DEWAWI_* variables it keeps the
# names only, because some of them carry passwords or key files.
ENVIRONMENT = ('DEWAWI_MARIADB_TEST_BASEDIR', 'DEWAWI_MAIL_TIMING', 'DEWAWI_TEST_OVERLAY', 'LD_LIBRARY_PATH', 'PHP_CLI_SERVER_WORKERS', 'LANG', 'LC_ALL', 'TZ')
CHECK_COUNT = re.compile(rb'(\d+)')
# The check count of a PASS line: a number followed by "checks" or "assertions" ("(12 checks)", "851 checks on"),
# otherwise the number right after the mark ("PASS: 82 start view checks"); a digit inside a name or a width
# ("PASS e6-values-proof", "at 390px") is no count (VM-117).
COUNTED = re.compile(rb'(?<![\w.,/-])(\d+) (?:checks?|assertions)\b')
LEADING = re.compile(rb'\W*(\d+)\b')


def git(*args, cwd):
    return subprocess.run(['git', *args], cwd=cwd, check=True, capture_output=True, text=True).stdout.strip()


def shared_checkout(path):
    """The checkout whose locks every session shares: a clone of a local checkout follows its origin back to it, so that
    tests/run.py started in a test copy still waits for the shared locks and writes the shared run log."""
    seen = set()
    while path not in seen:
        seen.add(path)
        url = subprocess.run(['git', '-C', str(path), 'remote', 'get-url', 'origin'], capture_output=True, text=True).stdout.strip()
        origin = Path(url).resolve() if url and Path(url).is_dir() else None
        if not origin or not (origin / 'tests/run.py').is_file():
            return path
        path = origin
    return path


def stat(pid):
    """(ppid, session, start time) of a process, or None when it has ended (also when it waits to be reaped)."""
    try:
        fields = Path(f'/proc/{pid}/stat').read_text().rsplit(')', 1)[1].split()
    except (OSError, IndexError):
        return None
    return None if fields[0] == 'Z' else (int(fields[1]), int(fields[3]), int(fields[19]))


def pss_kb(pid):
    try:
        for line in Path(f'/proc/{pid}/smaps_rollup').read_text().splitlines():
            if line.startswith('Pss:'):
                return int(line.split()[1])
    except OSError:
        pass
    return 0


def disk_bytes(path):
    total = 0
    for base, dirs, files in os.walk(path, onerror=lambda error: None):
        for name in dirs + files:
            try:
                total += os.lstat(os.path.join(base, name)).st_blocks * 512
            except OSError:
                pass
    return total


def machine():
    """Available memory and free space in /tmp of the machine, in bytes."""
    memory = next(int(line.split()[1]) * 1024 for line in Path('/proc/meminfo').read_text().splitlines() if line.startswith('MemAvailable:'))
    tmp = os.statvfs(TMP)
    return memory, tmp.f_bavail * tmp.f_frsize


class Run:
    """The processes of the run: its session, plus every descendant, also those that start a session of their own.

    The runner is the subreaper of the run, so a descendant whose parent ended becomes its child instead of init's."""

    def __init__(self, root_pid, before):
        self.root = root_pid
        self.runner = os.getpid()
        self.sid = root_pid
        self.before = before
        self.known = {}       # pid -> start time, for every process seen as part of the run
        self.dirs = set()     # /tmp/dewawi-* directories new since the start and named by own processes
        self.peak_pss = self.peak_procs = self.peak_disk = 0
        self.low_memory = self.low_tmp = None  # lowest MemAvailable and free /tmp space of the machine, in bytes
        self.stop = threading.Event()
        self.lock = threading.Lock()

    def scan(self):
        table = {}
        for entry in os.listdir('/proc'):
            if entry.isdigit() and (info := stat(int(entry))):
                table[int(entry)] = info
        alive = set()
        for pid, (ppid, sid, start) in sorted(table.items(), key=lambda item: item[1][2]):
            if pid == self.root or sid == self.sid or ppid == self.runner or ppid in alive or self.known.get(pid) == start:
                alive.add(pid)
                with self.lock:
                    if pid not in self.known:
                        self.known[pid] = start
                        self.note(pid)
        return alive

    def note(self, pid):
        try:
            command = Path(f'/proc/{pid}/cmdline').read_bytes().replace(b'\0', b' ').decode(errors='replace')
        except OSError:
            return
        for name in OWN_DIR.findall(command):
            if name not in self.before:
                self.dirs.add(TMP / name)

    def watch(self, run_dir):
        tick = 0
        while True:
            self.reap_adopted()
            alive = self.scan()
            self.peak_procs = max(self.peak_procs, len(alive))
            self.peak_pss = max(self.peak_pss, sum(pss_kb(pid) for pid in alive))
            memory, tmp = machine()
            self.low_memory = memory if self.low_memory is None else min(self.low_memory, memory)
            self.low_tmp = tmp if self.low_tmp is None else min(self.low_tmp, tmp)
            if tick % 5 == 0:
                with self.lock:
                    paths = [run_dir] + sorted(self.dirs)
                self.peak_disk = max(self.peak_disk, sum(disk_bytes(path) for path in paths))
            tick += 1
            if self.stop.wait(1):
                break

    def remaining(self):
        alive = self.scan()
        return [pid for pid in alive if pid != self.runner and stat(pid) and stat(pid)[2] == self.known.get(pid)]

    def reap_adopted(self):
        """Collect the adopted descendants that have ended, so a long run does not gather zombies; never the suite itself,
        whose exit status the main thread reads."""
        for entry in os.listdir('/proc'):
            if not entry.isdigit() or int(entry) == self.root:
                continue
            try:
                fields = Path(f'/proc/{entry}/stat').read_text().rsplit(')', 1)[1].split()
            except (OSError, IndexError):
                continue
            if fields[0] == 'Z' and int(fields[1]) == self.runner:
                try:
                    os.waitpid(int(entry), os.WNOHANG)
                except ChildProcessError:
                    pass

    @staticmethod
    def reap():
        """Collect the ended descendants the runner adopted as their subreaper."""
        try:
            while os.waitpid(-1, os.WNOHANG)[0]:
                pass
        except ChildProcessError:
            pass

    def stop_all(self):
        """Stop what is left of the run: SIGTERM, then SIGKILL; returns the number of processes found."""
        left = self.remaining()
        for sig in (signal.SIGTERM, signal.SIGKILL):
            for pid in self.remaining():
                try:
                    os.kill(pid, sig)
                except ProcessLookupError:
                    pass
            deadline = time.monotonic() + 10
            while True:
                self.reap()
                if not self.remaining() or time.monotonic() >= deadline:
                    break
                time.sleep(0.2)
            if not self.remaining():
                break
        return len(left)


MARK = re.compile(rb'^\W*(PASS|SKIP)\b')
# The closing formats of suites without PASS lines that also report a complete pass, each only as the end of the output
# (tests/README.md): the counted OK line, the summary of Python's unittest and a closing JSON object with status passed.
# Zero checks or tests are no pass.
CHECKS_OK = re.compile(rb'OK \([1-9]\d* checks?\)')
UNITTEST_RAN = re.compile(rb'Ran [1-9]\d* tests? in ')
UNITTEST_SKIPPED = re.compile(rb'OK \((?:skipped|expected failures)=\d+(?:, (?:skipped|expected failures)=\d+)*\)')
JSON_LIMIT = 16 << 20


def closing(last, ran, document):
    """The closing format the output ends with ('checks', 'unittest', 'json', 'unittest-skip' or None) and its check count."""
    if CHECKS_OK.fullmatch(last):
        return 'checks', int(CHECK_COUNT.search(last).group(1))
    if ran and last == b'OK':
        return 'unittest', int(CHECK_COUNT.search(ran).group(1))
    if ran and UNITTEST_SKIPPED.fullmatch(last):
        return 'unittest-skip', None
    if document and last.endswith(b'}'):
        try:
            parsed = json.loads(document)
        except ValueError:
            return None, None
        if isinstance(parsed, dict) and parsed.get('status') == 'passed' and ('checks' not in parsed or type(parsed['checks']) is int and parsed['checks'] > 0):
            return 'json', parsed.get('checks')
    return None, None


def relay(stream, log, marks):
    """Pass the output through, count the lines that start with PASS or SKIP, note a closing format the output ends with
    and log the lines with the seconds since start."""
    target = log.open('ab') if log else None
    began = time.monotonic()
    last, ran, document = b'', None, None
    for line in iter(stream.readline, b''):
        sys.stdout.buffer.write(line)
        sys.stdout.buffer.flush()
        if target:
            target.write(b'[%7.1f] ' % (time.monotonic() - began) + line)
        if match := MARK.match(line):
            marks[match.group(1).decode()] += 1
            if match.group(1) == b'PASS' and (count := COUNTED.search(line, match.end()) or LEADING.match(line, match.end())):
                marks['checks'] = int(count.group(1))
        if line.startswith(b'{'):
            document = bytearray()
        if document is not None:
            document += line
            if len(document) > JSON_LIMIT:
                document = None
        if stripped := line.strip():
            last = stripped
            ran = stripped if UNITTEST_RAN.match(stripped) else ran
    marks['format'], counted = closing(last, ran, document)
    if not marks['PASS'] and counted is not None:
        marks['checks'] = counted
    if target:
        target.close()


def rating(result, marks):
    """Status and exit code of the run; only a complete, unskipped run with a PASS line passes."""
    if result.get('stopped') == 'time limit':
        return 'TIMEOUT', 124
    if result.get('stopped') == 'interrupted' or not isinstance(result.get('exit'), int) or result['exit'] < 0:
        return 'INTERRUPTED', 130
    if result['exit']:
        return 'FAIL', result['exit']
    if marks['SKIP'] or marks.get('format') == 'unittest-skip':
        return 'SKIP', 77
    if not marks['PASS'] and marks.get('format') not in ('checks', 'unittest', 'json'):
        return 'NO-PASS', 78
    return 'PASS', 0


PRIORITIES = ('acceptance', 'fix', 'focus', 'normal')
QUEUE = 'dewawi-tests-queue.json'
AGING_S = 30 * 60  # a normal run that has waited this long is ordered with the focus runs, by arrival; never above focus


def rank(ticket, now):
    """The priority a waiting ticket is ordered by: its own, or focus once a normal ticket has waited AGING_S."""
    if ticket['priority'] == 'normal' and now - ticket['enqueued'] >= AGING_S:
        return 'focus'
    return ticket['priority']


def process_start(pid):
    """Start time of a process in clock ticks since boot, or None when it is gone; tells a reused PID apart."""
    try:
        return int(Path(f'/proc/{pid}/stat').read_text().rsplit(')', 1)[1].split()[19])
    except (OSError, IndexError, ValueError):
        return None


def valid_ticket(ticket):
    return (isinstance(ticket, dict) and type(ticket.get('pid')) is int and type(ticket.get('start')) is int and ticket.get('priority') in PRIORITIES
            and type(ticket.get('enqueued')) in (int, float) and ticket.get('state') in ('waiting', 'running'))


MAX_SLOTS = 4
LOCKS = ('dewawi-tests.lock', 'dewawi-tests-gate.lock', *(f'dewawi-tests-slot{number}.lock' for number in range(1, MAX_SLOTS + 1)))


def slot_count(git_dir):
    """Number of test slots: 1 while dewawi-tests-single-slot exists, else the number in dewawi-tests-slots (1 to
    MAX_SLOTS, for the approved measurement), else 2. Anything else in that file counts as 2."""
    if (git_dir / 'dewawi-tests-single-slot').exists():
        return 1
    try:
        count = int((git_dir / 'dewawi-tests-slots').read_text().strip())
    except (OSError, ValueError):
        return 2
    return count if 1 <= count <= MAX_SLOTS else 2
SESSION = re.compile(r'/tmp/claude-\d+/[^/]+/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?:/|$)')
SCRIPT = re.compile(r'(?<![\w./-])/?(?:[\w.-]+/)*tests/[\w./-]+\.(?:py|php|sh)$')  # only the path, not what precedes it in the word


def lock_holders(git_dir):
    """PID -> names of the test locks it holds, from /proc/locks; read only."""
    inodes = {}
    for name in LOCKS:
        try:
            info = os.stat(git_dir / name)
        except OSError:
            continue
        inodes[(os.major(info.st_dev), os.minor(info.st_dev), info.st_ino)] = name
    holders = {}
    try:
        lines = Path('/proc/locks').read_text().splitlines()
    except OSError:
        return holders
    for line in lines:
        fields = line.split()
        if '->' in fields or len(fields) < 6:
            continue  # a blocked request, not a held lock
        try:
            major, minor, inode = fields[5].split(':')
            key, pid = (int(major, 16), int(minor, 16), int(inode)), int(fields[4])
        except ValueError:
            continue
        if key in inodes:
            holders.setdefault(pid, set()).add(inodes[key])
    return holders


def describe(pid):
    """What identifies the run of a process: working directory, program and test scripts of its command line and the
    Claude session in their paths; no other words of the command line and nothing of its environment."""
    try:
        cwd = os.readlink(f'/proc/{pid}/cwd')
        words = Path(f'/proc/{pid}/cmdline').read_bytes().split(b'\0')
    except OSError:
        return None
    words = [word.decode(errors='replace') for word in words if word]
    scripts = [match.group(0) for word in words[1:] if (match := SCRIPT.search(word))][:4]
    session = next((match.group(1) for text in [cwd, *scripts] if (match := SESSION.search(text))), None)
    return {'pid': pid, 'start': process_start(pid), 'cwd': cwd, 'program': os.path.basename(words[0]) if words else None, 'scripts': scripts, 'session': session}


class Queue:
    """The tickets of the runs in dewawi-tests-queue.json: waiting ones in the order of priority and arrival, and running ones.

    Only the first waiting run takes the locks; the others wait behind it. A ticket whose process is gone, and anything in
    the file that is no ticket, is dropped; a run whose own ticket went missing puts it back with its arrival time."""

    def __init__(self, git_dir):
        self.path = git_dir / QUEUE
        self.lock = git_dir / 'dewawi-tests-queue.lock'
        self.ticket = None
        self.aged = False     # the run waited long enough to be ordered with the focus runs
        self.tickets = []
        self.untracked = {}   # (pid, start) -> description of a lock holder without ticket the run waited behind
        self.observed = 0.0

    def same(self, ticket):
        return (ticket['pid'], ticket['start']) == (self.ticket['pid'], self.ticket['start'])

    def change(self, edit=None):
        with open(self.lock, 'a') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            try:
                read = self.path.read_text() if self.path.exists() else '[]'
                tickets = json.loads(read)
            except (OSError, ValueError):
                read, tickets = None, []
            tickets = [ticket for ticket in tickets if valid_ticket(ticket) and process_start(ticket['pid']) == ticket['start']] if isinstance(tickets, list) else []
            if self.ticket and not any(self.same(ticket) for ticket in tickets):
                tickets.append(dict(self.ticket))
            if edit:
                edit(tickets)
            now = time.time()
            # The aging is written into the ticket, so runners of every version, also those that know no aging, see one order.
            for ticket in tickets:
                if ticket['state'] == 'waiting' and rank(ticket, now) != ticket['priority']:
                    ticket.update(priority=rank(ticket, now), aged=True)
            tickets.sort(key=lambda ticket: (ticket['state'] != 'running', PRIORITIES.index(ticket['priority']), ticket['enqueued']))
            self.tickets = tickets
            text = json.dumps(tickets, indent=1) + '\n'
            if text != read:
                temporary = self.path.with_name(self.path.name + f'.{os.getpid()}')
                temporary.write_text(text)
                temporary.replace(self.path)
            return tickets

    def enter(self, priority, pilot, command, commit):
        self.ticket = {'pid': os.getpid(), 'start': process_start(os.getpid()), 'priority': priority, 'pilot': pilot, 'command': ' '.join(command)[:200],
                       'commit': commit[:8], 'enqueued': round(time.time(), 3), 'state': 'waiting'}
        self.change()

    def place(self):
        """Position of this run among the waiting runs, 0 when it is its turn."""
        waiting = [ticket for ticket in self.change() if ticket['state'] == 'waiting']
        self.aged = any(self.same(ticket) and ticket.get('aged') is True for ticket in waiting)
        return next((number for number, ticket in enumerate(waiting) if self.same(ticket)), len(waiting))

    def observe(self, git_dir):
        """Note, every five seconds while it is this run's turn, the processes that hold a test lock without a ticket
        (runners before the queue, the bare flock line); only read, nothing of theirs is touched."""
        if time.monotonic() - self.observed < 5 or len(self.untracked) >= 20:
            return
        self.observed = time.monotonic()
        ticketed = {ticket['pid'] for ticket in self.tickets} | {os.getpid()}
        for pid, names in lock_holders(git_dir).items():
            if pid not in ticketed and (info := describe(pid)) and (pid, info['start']) not in self.untracked:
                self.untracked[(pid, info['start'])] = info | {'locks': sorted(names)}

    def mark(self, **values):
        self.ticket.update(values)
        self.change(lambda tickets: [ticket.update(values) for ticket in tickets if self.same(ticket)])

    def leave(self):
        if self.ticket:
            ticket, self.ticket = self.ticket, None
            self.change(lambda tickets: tickets.__setitem__(slice(None), [t for t in tickets if (t['pid'], t['start']) != (ticket['pid'], ticket['start'])]))


def show_queue(git_dir):
    """Print the running runs and the waiting ones in the order they start; returns 0."""
    tickets = Queue(git_dir).change()
    now = time.time()
    print(f'{sum(t["state"] == "running" for t in tickets)} running, {sum(t["state"] == "waiting" for t in tickets)} waiting')
    for position, ticket in enumerate(tickets):
        where = f"slot {ticket['slot']}" if ticket.get('slot') else 'slot' if ticket.get('pilot') else 'exclusive'
        shown = 'normal+' if ticket.get('aged') is True else ticket['priority']
        print(f"{'running' if ticket['state'] == 'running' else position - sum(t['state'] == 'running' for t in tickets) + 1:>7}  {shown:10} {where:9} {(now - ticket['enqueued']) / 60:6.1f} min  {str(ticket.get('commit', '')):8}  {str(ticket.get('command', ''))[:90]}")
    return 0


def take_lock(git_dir, pilot, interrupted, place=lambda: 0, observe=lambda: None):
    """Hold the test lock exclusively, or in one of the test slots (slot_count) shared with the other slot runs, once it
    is the run's turn.

    While dewawi-tests-single-slot exists in the Git directory, the slot runs use slot 1 only, one after the other.
    flock does not favour a waiting exclusive lock over new shared ones, so every run passes dewawi-tests-gate.lock:
    an exclusive run holds the gate while it waits, which keeps new slot runs out, and a slot run takes its slot
    before the gate, so slot runs waiting for a slot hold nothing an exclusive run waits for. All locks are only tried;
    whenever place() says that another run of the queue comes first, the run lets go of what it holds and waits again;
    the next run in line asks five times a second, the ones behind it once a second."""
    def attempt(path, mode):
        handle = open(git_dir / path, 'a')
        try:
            fcntl.flock(handle, mode | fcntl.LOCK_NB)
        except BlockingIOError:
            handle.close()
            return None
        return handle
    slot = gate = None
    while True:
        if interrupted.is_set():
            raise KeyboardInterrupt
        position = place()
        if position:
            for handle in (slot, gate):
                if handle:
                    handle.close()
            slot = gate = None
        elif pilot and not slot:
            for number in range(1, slot_count(git_dir) + 1):
                if handle := attempt(f'dewawi-tests-slot{number}.lock', fcntl.LOCK_EX):
                    slot = (handle, number)
                    break
            else:
                slot = None
            if slot:
                slot, number = slot
                continue
        else:
            gate = gate or attempt('dewawi-tests-gate.lock', fcntl.LOCK_EX)
            main = gate and attempt('dewawi-tests.lock', fcntl.LOCK_SH if pilot else fcntl.LOCK_EX)
            if main:
                gate.close()
                return ([slot, main] if pilot else [main]), (number if pilot else None)
            if pilot and gate:
                gate.close()
                gate = None
        if not position:
            observe()
        time.sleep(0.2 if position <= 1 else 1)


def shims(run_dir):
    """chromium and chromedriver with TMPDIR in the run directory, unless the suite gave them a directory of their own.

    The path stays short for Chromium's socket names."""
    bin_dir, browser_tmp = run_dir / 'bin', run_dir / 't'
    bin_dir.mkdir()
    browser_tmp.mkdir()
    for name in ('chromium', 'chromium-browser', 'chromedriver'):
        if real := shutil.which(name):
            shim = bin_dir / name
            shim.write_text(f'#!/bin/sh\ncase "${{TMPDIR:-/tmp}}" in /tmp|/tmp/) export TMPDIR={browser_tmp};; esac\nexec {real} "$@"\n')
            shim.chmod(0o755)
    return bin_dir


def mariadb_version(environment):
    """Version of the mariadbd a suite starts: that of DEWAWI_MARIADB_TEST_BASEDIR, else the one found through PATH."""
    base = environment.get('DEWAWI_MARIADB_TEST_BASEDIR')
    server = str(Path(base) / 'bin/mariadbd') if base else shutil.which('mariadbd', path=environment['PATH'])
    try:
        output = subprocess.run([server, '--version'], env=environment, capture_output=True, text=True, timeout=20).stdout if server else ''
    except (OSError, subprocess.TimeoutExpired):
        output = ''
    return match.group(1) if (match := re.search(r'Ver (\S+)', output)) else None


def evaluate(path, since):
    """Per suite: runs alone and beside another run, their times, memory, disk and results; machine lows; returns 0."""
    start = time.mktime(time.strptime(since, '%Y-%m-%d')) if since else 0
    runs = [entry for entry in map(json.loads, path.read_text().splitlines() if path.exists() else []) if entry.get('began_at', 0) >= start]
    for entry in runs:
        entry['beside'] = any(other is not entry and other['began_at'] < entry['ended_at'] and entry['began_at'] < other['ended_at'] for other in runs)
        entry['suite'] = next((word for word in entry['command'] if word.endswith(('.py', '.php'))), ' '.join(entry['command']))
    edges = sorted([(entry['began_at'], 1) for entry in runs] + [(entry['ended_at'], -1) for entry in runs], key=lambda edge: (edge[0], edge[1]))
    level = most = 0
    for _, step in edges:
        level += step
        most = max(most, level)
    median = lambda values: sorted(values)[len(values) // 2] if values else None
    p90 = lambda values: sorted(values)[min(len(values) - 1, round(0.9 * (len(values) - 1)))] if values else None
    print(f'{len(runs)} runs in {path}' + (f' since {since}' if since else '') + f'; at most {most} at the same time')
    if runs:
        lows = [entry for entry in runs if 'low_memory_mb' in entry]
        if lows:
            print(f"lowest available memory {min(entry['low_memory_mb'] for entry in lows)} MB, lowest free /tmp {min(entry['low_tmp_free_mb'] for entry in lows)} MB")
    waits = [entry['lock_wait_s'] for entry in runs if 'lock_wait_s' in entry]
    if waits:
        print(f'lock wait median {median(waits) / 60:.1f} min, p90 {p90(waits) / 60:.1f} min, longest {max(waits) / 60:.1f} min')
    behind = [holder for entry in runs for holder in entry.get('untracked_holders', [])]
    if behind:
        print(f"{sum(1 for entry in runs if entry.get('untracked_holders'))} runs waited behind lock holders without a ticket:")
        groups = {}
        for holder in behind:
            groups.setdefault((holder.get('session') or '-', holder.get('cwd') or '-'), set()).add((holder['pid'], holder.get('start')))
        for (session, cwd), pids in sorted(groups.items(), key=lambda item: -len(item[1])):
            print(f'  {len(pids):>3} processes  session {session}  in {cwd}')
    print(f"{'suite':52} {'alone':>5} {'beside':>6} {'s alone':>8} {'s beside':>8} {'s p90':>6} {'wait p90':>8} {'PSS MB':>7} {'disk MB':>7} {'checks':>6}  {'mariadb':16}  results")
    for suite in sorted({entry['suite'] for entry in runs}):
        own = [entry for entry in runs if entry['suite'] == suite]
        alone, beside = [entry for entry in own if not entry['beside']], [entry for entry in own if entry['beside']]
        results = ', '.join(f"{status} {'beside' if flag else 'alone'} {sum(1 for entry in own if entry['status'] == status and entry['beside'] == flag)}"
                            for status in sorted({entry['status'] for entry in own}) for flag in (False, True)
                            if any(entry['status'] == status and entry['beside'] == flag for entry in own))
        fmt = lambda value: '-' if value is None else f'{value:.0f}'
        wait = p90([e['lock_wait_s'] for e in own if 'lock_wait_s' in e])
        counted = next((e['checks'] for e in reversed(own) if e['status'] == 'PASS' and 'checks' in e), None)
        versions = ','.join(sorted({e['mariadb'] for e in own if e.get('mariadb')})) or '-'
        print(f"{suite[-52:]:52} {len(alone):>5} {len(beside):>6} {fmt(median([e['suite_s'] for e in alone if 'suite_s' in e])):>8} {fmt(median([e['suite_s'] for e in beside if 'suite_s' in e])):>8}"
              f" {fmt(p90([e['suite_s'] for e in own if 'suite_s' in e])):>6} {'-' if wait is None else f'{wait / 60:.1f}m':>8}"
              f" {fmt(max((e.get('peak_pss_mb', 0) for e in own), default=None)):>7} {fmt(max((e.get('peak_disk_mb', 0) for e in own), default=None)):>7} {fmt(counted):>6}  {versions[:16]:16}  {results}")
        if any(entry['status'] != 'PASS' for entry in beside) and any(entry['status'] == 'PASS' for entry in alone):
            print(f'  check: {suite} failed beside another run but passed alone')
    return 0


def output_of(command):
    try:
        return subprocess.run(command, capture_output=True, text=True, timeout=30).stdout.strip().splitlines()[0]
    except (OSError, IndexError, subprocess.SubprocessError):
        return None


def plain_script(copy, command):
    """Whether the command is a script of the copy started by its interpreter, with no inline code and no word, also not
    the value of --option=value, naming an existing path outside the copy. Only such runs are taken over: what a wrapper
    or inline code reads beside the copy is not in the fingerprint."""
    words = list(command)
    if not words or words[0] not in INTERPRETERS:
        return False
    rest = words[1:]
    while rest and rest[0].startswith('-'):
        if rest.pop(0) not in INTERPRETER_FLAGS:
            return False
    if not rest or os.path.isabs(rest[0]) or not (copy / rest[0]).is_file() or copy not in (copy / rest[0]).resolve().parents:
        return False
    for word in rest:
        for candidate in {word, word.split('=', 1)[-1]}:
            path = Path(candidate) if os.path.isabs(candidate) else copy / candidate
            if candidate and os.path.lexists(path) and path.resolve() != copy and copy not in path.resolve().parents:
                return False
    return True


def plain_environment(copy, environment):
    """Whether no variable brings in inputs beside the copy: no overlay or other test root, no Python path or PHP ini, and
    no other recorded or DEWAWI_* value naming an existing path outside the copy, absolute or relative to it. The MariaDB
    installation is in the fingerprint by its version, TMPDIR is a place to work, not an input."""
    if any(environment.get(name) for name in ('DEWAWI_TEST_OVERLAY', 'DEWAWI_TEST_ROOT', 'PYTHONPATH', 'PHPRC', 'PHP_INI_SCAN_DIR')):
        return False
    for name, value in environment.items():
        if name in ('DEWAWI_MARIADB_TEST_BASEDIR', 'TMPDIR') or not (name in ENVIRONMENT + TOOL_ENVIRONMENT or name.startswith('DEWAWI_')):
            continue
        for candidate in [part for item in value.split(os.pathsep) for part in {item, item.split('=', 1)[-1]}]:
            path = Path(candidate) if os.path.isabs(candidate) else copy / candidate
            if candidate and os.path.lexists(path) and path.resolve() != copy and copy not in path.resolve().parents:
                return False
    return True


def changed_files(copy):
    """The uncommitted, untracked and ignored files of the copy except vendor and Python caches, with both names of a rename."""
    fields = subprocess.run(['git', 'status', '--porcelain=v1', '-z', '--untracked-files=all', '--ignored=matching', '--', '.', ':!vendor'],
                            cwd=copy, capture_output=True, check=True).stdout.split(b'\0')
    names = set()
    while fields:
        field = fields.pop(0)
        if len(field) > 3:
            names.add(field[3:].decode(errors='surrogateescape'))
            if field[0:1] in b'RC' or field[1:2] in b'RC':
                names.add(fields.pop(0).decode(errors='surrogateescape'))
    return sorted(name for name in names if '__pycache__' not in Path(name).parts and not name.endswith('.pyc'))


def fingerprint(copy, command, environment):
    """What decides the result of a run: the tree of the copy with its uncommitted and untracked files, its tags, the vendor
    packages, the command, the variables, the versions of MariaDB, PHP, Apache, Python, Chromium and chromedriver and the
    runner itself. Until tests/suites.json names the input paths of a suite, the whole tree counts."""
    files = changed_files(copy)
    present = [name for name in files if os.path.isfile(copy / name) and not os.path.islink(copy / name)]
    hashes = subprocess.run(['git', 'hash-object', '--stdin-paths'], cwd=copy, input='\n'.join(present), capture_output=True, text=True, check=True).stdout.split() if present else []
    work = dict(zip(present, hashes))
    installed = copy / 'vendor/composer/installed.json'
    parts = {
        'tree': git('rev-parse', 'HEAD^{tree}', cwd=copy),
        'changed': [[name, work.get(name, os.readlink(copy / name) if os.path.islink(copy / name) else 'deleted'), os.access(copy / name, os.X_OK)] for name in files],
        'vendor': hashlib.sha256(installed.read_bytes()).hexdigest() if installed.is_file() else None,
        'command': command,
        'env': {name: environment[name] for name in ENVIRONMENT + TOOL_ENVIRONMENT if name in environment},
        # The slot is given by the runner and says nothing about the tested state.
        'other_env': {name: hashlib.sha256(environment[name].encode()).hexdigest() for name in sorted(environment) if name.startswith('DEWAWI_') and name not in ENVIRONMENT + ('DEWAWI_TEST_SLOT',)},
        'mariadb': mariadb_version(environment),
        'php': output_of(['php', '-v']),
        'php_setup': hashlib.sha256(b''.join(subprocess.run(['php', *option], capture_output=True, timeout=30).stdout for option in (['-m'], ['-r', 'echo serialize(ini_get_all(null, false));']))).hexdigest() if shutil.which('php') else None,
        'chromium': output_of(['chromium', '--version']),
        'chromedriver': output_of(['chromedriver', '--version']),
        'apache': output_of(['apache2', '-v']),
        'python': output_of(['python3', '--version']),
        'tags': hashlib.sha256(subprocess.run(['git', 'show-ref', '--tags'], cwd=copy, capture_output=True).stdout).hexdigest(),
        'runner': hashlib.sha256(Path(__file__).read_bytes()).hexdigest(),
    }
    return hashlib.sha256(json.dumps(parts, sort_keys=True).encode()).hexdigest()


def reusable(git_dir, print_, now):
    """The last run with this fingerprint if it passed, in the last week and the same year, with its run id (its line in the run
    log, as `grep -n` counts it) as `run`; a later failure is never hidden."""
    try:
        lines = (git_dir / RUN_LOG).read_text().splitlines()
    except OSError:
        return None
    for number in range(len(lines), 0, -1):
        try:
            entry = json.loads(lines[number - 1])
        except ValueError:
            continue
        if entry.get('fingerprint') == print_ and not entry.get('reused_from'):
            ended = entry.get('ended_at', 0)
            if entry.get('status') == 'PASS' and now - ended <= REUSE_S and time.localtime(ended).tm_year == time.localtime(now).tm_year:
                return dict(entry, run=number)
            return None
    return None


def serial_word(command):
    """The word that makes a command one of the serial suites of tests/README.md, or None."""
    serial = next((word for word in command if (path := os.path.normpath(word)) in SERIAL or path.endswith(tuple('/' + name for name in SERIAL))), None)
    return serial or next((f'{word} {flag}' for word in command for name, flag in SERIAL_VARIANTS.items()
                           if ((path := os.path.normpath(word)) == name or path.endswith('/' + name)) and flag in command), None)


def read_steps(path):
    """The steps of a chain file: one command per line, empty lines and # comments skipped. A line
    `expect-fail MARKER -- COMMAND` is a mutant step: it counts only as a FAIL whose output contains MARKER."""
    steps = []
    for number, line in enumerate(Path(path).read_text().splitlines(), 1):
        words = shlex.split(line, comments=True)
        if not words:
            continue
        marker = None
        if words[0] == 'expect-fail':
            if len(words) < 3 or not words[1].strip() or words[1] == '--':
                raise ValueError(f'line {number}: expect-fail needs a marker and a command')
            marker, words = words[1], words[2:]
        words = words[1:] if words[:1] == ['--'] else words
        if not words:
            raise ValueError(f'line {number}: no command')
        steps.append((marker, words))
    if not steps:
        raise ValueError('no steps')
    return steps


def chain(args):
    """Run the steps of args.steps one after another in one copy under one ticket. Each step is an ordinary run of its
    own (isolation, limits, takeover and run log line) that uses the lock this run holds. Between steps the chain gives
    its lock back and queues again whenever a waiting run would start before a new ticket of the same priority, so it
    never holds a slot longer than single runs would. The chain ends at the first step that does not turn out as
    expected; the steps after it are reported as not run."""
    try:
        steps = read_steps(args.steps)
    except (OSError, ValueError) as error:
        print(f'run: --steps {args.steps}: {error}', file=sys.stderr)
        return 2
    for marker, command in steps:
        if args.pilot and (serial := serial_word(command)):
            print(f'run: {serial} measures times or concurrency and runs only under the ordinary lock; start the chain without --pilot', file=sys.stderr)
            return 2
        if any(os.path.normpath(word) == MAIL_SUITE or os.path.normpath(word).endswith('/' + MAIL_SUITE) for word in command):
            print(f'run: {MAIL_SUITE} starts its timing suite as a run of its own; run it alone, not in a chain', file=sys.stderr)
            return 2
    shared = args.shared.resolve()
    git_dir = Path(git('rev-parse', '--path-format=absolute', '--git-common-dir', cwd=shared))
    work = Path(tempfile.mkdtemp(prefix='dewawi-run-', dir=TMP))
    if args.copy:
        copy = args.copy.resolve()
    else:
        copy = work / 'dewawi'
        revision = git('rev-parse', '--verify', (args.commit or 'HEAD') + '^{commit}', cwd=shared)
        subprocess.run(['git', 'clone', '-q', '--no-checkout', str(shared), str(copy)], check=True)
        git('checkout', '-q', '--detach', revision, cwd=copy)
        if (shared / 'vendor').is_dir():
            (copy / 'vendor').symlink_to(shared / 'vendor')
    commit = git('rev-parse', 'HEAD', cwd=copy)
    runner = [sys.executable, '-B', str(Path(__file__).resolve()), '--shared', str(shared), '--in', str(copy), '--timeout', str(args.timeout), '--grace', str(args.grace), '--priority', args.priority]
    queue, handles, slot, child, outcomes = Queue(git_dir), [], None, None, []
    signal.signal(signal.SIGTERM, signal.default_int_handler)
    try:
        for index, (marker, command) in enumerate(steps):
            if not handles:
                waited = time.monotonic()
                queue.enter(args.priority, args.pilot, ['chain', f'{index + 1}/{len(steps)}', *command], commit)
                handles, slot = take_lock(git_dir, args.pilot, threading.Event(), queue.place, lambda: queue.observe(git_dir))
                queue.mark(state='running', slot=slot)
                print(f'run: chain {index + 1}/{len(steps)} got the lock after {time.monotonic() - waited:.1f} s' + (f' (pilot slot {slot})' if slot else ''), file=sys.stderr, flush=True)
            report, log = work / f'step{index + 1}.json', work / f'step{index + 1}.log'
            # A mutant step always runs; a failure is never taken over anyway.
            options = ['--held', str(slot or 0), '--report', str(report), '--log', str(log)] + (['--fresh'] if args.fresh or marker else []) + (['--keep'] if args.keep else [])
            child = subprocess.Popen(runner + options + ['--'] + command)
            child.wait()
            child = None
            try:
                result = json.loads(report.read_text().splitlines()[-1])
            except (OSError, ValueError, IndexError):
                result = {'status': 'FAIL'}  # no report of the step: never a pass
            status = result['status']
            if marker:
                # Only a FAIL at the expected check kills the mutant; a crash, time limit or setup error does not.
                found = log.exists() and marker in log.read_text(errors='replace')
                expected = status == 'FAIL' and result.get('exit') != 126 and found
                outcomes.append((command, f'{status}, expected FAIL with "{marker}"' + ('' if found else ', marker not found'), expected))
            else:
                expected = status == 'PASS'
                outcomes.append((command, status + (' (taken over)' if result.get('reused_from') else ''), expected))
            for name, path in (('report', report), ('log', log)):
                if getattr(args, name) and path.exists():
                    with getattr(args, name).open('a') as target:
                        target.write(path.read_text(errors='replace'))
            if not expected:
                break
            if index + 1 < len(steps):
                now, own = time.time(), PRIORITIES.index(args.priority)
                waiting = [ticket for ticket in queue.change() if ticket['state'] == 'waiting' and not queue.same(ticket)]
                if any(PRIORITIES.index(rank(ticket, now)) <= own for ticket in waiting) or (slot and slot > slot_count(git_dir)):
                    queue.leave()
                    for handle in handles:
                        handle.close()
                    handles = []
                    print(f'run: chain gives its lock to a waiting run and queues again for step {index + 2}/{len(steps)}', file=sys.stderr, flush=True)
    except KeyboardInterrupt:
        if child and child.poll() is None:
            child.send_signal(signal.SIGINT)
            child.wait()
        outcomes.append((steps[len(outcomes)][1], 'INTERRUPTED', False))
    finally:
        queue.leave()
        for handle in handles:
            handle.close()
        if not args.keep:
            shutil.rmtree(work, ignore_errors=True)
    for number, (command, text, expected) in enumerate(outcomes, 1):
        print(f'run: step {number}/{len(steps)} {"as expected" if expected else "NOT as expected"}: {text}: {" ".join(command)}', file=sys.stderr)
    for number, (_, command) in enumerate(steps[len(outcomes):], len(outcomes) + 1):
        print(f'run: step {number}/{len(steps)} not run: {" ".join(command)}', file=sys.stderr)
    passed = len(outcomes) == len(steps) and all(expected for _, _, expected in outcomes)
    print(f'run: chain {"PASS" if passed else "FAIL"}: {sum(expected for _, _, expected in outcomes)} of {len(steps)} steps as expected', file=sys.stderr, flush=True)
    return 0 if passed else 130 if outcomes and outcomes[-1][1] == 'INTERRUPTED' else 1


def coupled(args, command):
    """The slot run of the mail suite without its wall-clock limits, then the timing suite under the ordinary lock in the same copy."""
    shared = args.shared.resolve()
    work = None
    if args.copy:
        copy = args.copy.resolve()
    else:
        work = Path(tempfile.mkdtemp(prefix='dewawi-run-', dir=TMP))
        copy = work / 'dewawi'
        revision = git('rev-parse', '--verify', (args.commit or 'HEAD') + '^{commit}', cwd=shared)
        subprocess.run(['git', 'clone', '-q', '--no-checkout', str(shared), str(copy)], check=True)
        git('checkout', '-q', '--detach', revision, cwd=copy)
        if (shared / 'vendor').is_dir():
            (copy / 'vendor').symlink_to(shared / 'vendor')
    options = ['--shared', str(shared), '--in', str(copy), '--timeout', str(args.timeout), '--grace', str(args.grace), '--priority', args.priority]
    options += [flag for flag, value in (('--keep', args.keep), ('--fresh', args.fresh)) if value]
    options += [item for option, value in (('--report', args.report), ('--log', args.log)) if value for item in (option, str(value))]
    runner = [sys.executable, '-B', str(Path(__file__).resolve())]
    child = None
    signal.signal(signal.SIGTERM, signal.default_int_handler)
    try:
        child = subprocess.Popen(runner + options + ['--pilot', '--coupled', '--'] + command)
        code = child.wait()
        if code:
            return code
        print(f'run: {MAIL_SUITE} passed without its wall-clock limits; {MAIL_TIMING[-1]} follows under the ordinary lock', file=sys.stderr, flush=True)
        child = subprocess.Popen(runner + options + ['--'] + MAIL_TIMING)
        return child.wait() or 0
    except KeyboardInterrupt:
        if child and child.poll() is None:
            child.send_signal(signal.SIGINT)
            child.wait()
        return 130
    finally:
        if work and not args.keep:
            shutil.rmtree(work, ignore_errors=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__.split('\n\n')[0])
    parser.add_argument('--commit', help='commit to test in a fresh clone (default HEAD of the shared checkout)')
    parser.add_argument('--in', dest='copy', type=Path, help='existing test copy to run in instead of a fresh clone')
    parser.add_argument('--shared', type=Path, help='shared checkout with the locks (default: this checkout, or the local checkout it was cloned from)')
    parser.add_argument('--timeout', type=float, default=3600, help='seconds the suite may run after it got the lock')
    parser.add_argument('--grace', type=float, default=120, help='seconds between SIGINT, SIGTERM and SIGKILL')
    parser.add_argument('--pilot', action='store_true', help='run in one of the parallel test slots, two unless dewawi-tests-slots says otherwise (not for the serial suites of tests/README.md)')
    parser.add_argument('--report', type=Path, help='append the measurement as one JSON line to this file')
    parser.add_argument('--log', type=Path, help='also write the output of the suite to this file, each line with its time')
    parser.add_argument('--keep', action='store_true', help='keep the run directory and new directories of the run')
    parser.add_argument('--summary', metavar='SINCE', nargs='?', const='', help='evaluate the shared run log (optionally from date YYYY-MM-DD) and exit')
    parser.add_argument('--priority', choices=PRIORITIES, default='normal', help='place in the queue: acceptance (release acceptance only), fix (a necessary correction), focus (the sessions coordination names as current priority) or normal')
    parser.add_argument('--queue', action='store_true', help='show the running and waiting runs and exit')
    parser.add_argument('--fresh', action='store_true', help='run the suite even if a passing run with the same fingerprint can be taken over')
    parser.add_argument('--coupled', action='store_true', help=argparse.SUPPRESS)
    parser.add_argument('--steps', type=Path, help='run the commands of this file one after another under one ticket (tests/README.md, chains)')
    parser.add_argument('--held', type=int, help=argparse.SUPPRESS)  # a step of a chain: the parent holds this slot (0: the exclusive lock)
    parser.add_argument('command', nargs=argparse.REMAINDER)
    args = parser.parse_args()
    args.shared = args.shared or shared_checkout(Path(__file__).resolve().parents[1])
    if args.queue:
        return show_queue(Path(git('rev-parse', '--path-format=absolute', '--git-common-dir', cwd=args.shared.resolve())))
    if args.summary is not None:
        return evaluate(Path(git('rev-parse', '--path-format=absolute', '--git-common-dir', cwd=args.shared.resolve())) / RUN_LOG, args.summary)
    command = args.command[1:] if args.command[:1] == ['--'] else args.command
    if args.commit and args.copy:
        parser.error('--commit and --in exclude each other')
    if args.steps:
        if command or args.held is not None:
            parser.error('--steps takes its commands from the file')
        return chain(args)
    if not command:
        parser.error('no suite given')
    serial = serial_word(command)
    if (args.pilot or args.held) and serial:
        print(f'run: {serial} measures times or concurrency and runs only under the ordinary lock; start it without --pilot', file=sys.stderr)
        return 2
    if args.pilot and not args.coupled and args.held is None and any(os.path.normpath(word) == MAIL_SUITE or os.path.normpath(word).endswith('/' + MAIL_SUITE) for word in command):
        return coupled(args, command)
    keep = args.keep or any('KEEP' in name for name in os.environ if name.startswith('DEWAWI_'))

    interrupted = threading.Event()

    def interrupt(signum, frame):
        if interrupted.is_set() or not suite:
            raise KeyboardInterrupt
        interrupted.set()

    suite = None
    signal.signal(signal.SIGINT, interrupt)
    signal.signal(signal.SIGTERM, interrupt)

    shared = args.shared.resolve()
    git_dir = Path(git('rev-parse', '--path-format=absolute', '--git-common-dir', cwd=shared))
    before = set(os.listdir(TMP))
    run_dir = Path(tempfile.mkdtemp(prefix='dewawi-run-', dir=TMP))
    result = {'command': command, 'run_dir': str(run_dir), 'pilot': args.pilot, 'priority': args.priority}
    handles = []
    queue = Queue(git_dir)
    run = None
    marks = {'PASS': 0, 'SKIP': 0, 'format': None, 'checks': None}
    try:
        started = time.monotonic()
        if args.copy:
            copy = args.copy.resolve()
        else:
            copy = run_dir / 'dewawi'
            revision = git('rev-parse', '--verify', (args.commit or 'HEAD') + '^{commit}', cwd=shared)
            subprocess.run(['git', 'clone', '-q', '--no-checkout', str(shared), str(copy)], check=True)
            git('checkout', '-q', '--detach', revision, cwd=copy)
            if (shared / 'vendor').is_dir():
                (copy / 'vendor').symlink_to(shared / 'vendor')
        result['commit'] = git('rev-parse', 'HEAD', cwd=copy)
        result['prepare_s'] = round(time.monotonic() - started, 1)
        environment = dict(os.environ, PATH=f'{shims(run_dir)}:{os.environ["PATH"]}')
        environment.pop('DEWAWI_MAIL_TIMING', None)
        if args.coupled:
            environment['DEWAWI_MAIL_TIMING'] = 'separate'
        result['env'] = {name: environment[name] for name in ENVIRONMENT if name in environment}
        result['env_names'] = sorted(name for name in os.environ if name.startswith('DEWAWI_') and name not in ENVIRONMENT)
        result['mariadb'] = mariadb_version(environment)
        result['fingerprint'] = fingerprint(copy, command, environment)
        program = command[0]
        target = copy / program if '/' in program else shutil.which(program, path=environment['PATH'])
        if not target or not os.path.isfile(target) or not os.access(target, os.X_OK):
            result['exit'] = 126
            print(f'run: cannot start {program} in {copy}; start a script with its interpreter, e.g. -- python3 -B tests/x/y.py', file=sys.stderr, flush=True)
            return 126

        # An acceptance run always runs; so do commands other than a plain script of the copy and suites reading beside it.
        fresh = args.fresh or args.priority == 'acceptance' or not plain_script(copy.resolve(), command) or not plain_environment(copy.resolve(), environment) or any(os.path.normpath(word).endswith(NO_REUSE) for word in command)
        earlier = None if fresh else reusable(git_dir, result['fingerprint'], time.time())
        if earlier:
            result.update(exit=0, reused_run=earlier['run'], reused_from=earlier['began_at'], reused_commit=earlier['commit'], at=round(time.time(), 1), checks=earlier.get('checks'))
            print(f'run: PASS taken over from run {earlier["run"]} of {time.strftime("%Y-%m-%d %H:%M:%S", time.localtime(earlier["began_at"]))} at {earlier["commit"][:8]} with the same fingerprint {result["fingerprint"][:12]}; --fresh runs it again', file=sys.stderr, flush=True)
            return 0
        waited = time.monotonic()
        if args.held is not None:
            # A step of a chain runs in the lock its parent holds, and only if the parent really holds it.
            needed = {'dewawi-tests.lock'} | ({f'dewawi-tests-slot{args.held}.lock'} if args.held else set())
            held = lock_holders(git_dir).get(os.getppid(), set())
            if not needed <= held or (not args.held and any(name.startswith('dewawi-tests-slot') for name in held)):
                print(f'run: --held {args.held}: the parent process does not hold that lock', file=sys.stderr, flush=True)
                return 2
            slot = args.held or None
            result['pilot'], result['chain_parent'] = bool(slot), os.getppid()
        else:
            queue.enter(args.priority, args.pilot, command, result['commit'])
            handles, slot = take_lock(git_dir, args.pilot, interrupted, queue.place, lambda: queue.observe(git_dir))
            queue.mark(state='running', slot=slot)
        result['lock_wait_s'] = round(time.monotonic() - waited, 1)
        if queue.aged:
            result['aged_after_s'] = AGING_S
        if queue.untracked:
            result['untracked_holders'] = list(queue.untracked.values())
        result['slot'] = slot
        if slot:
            result['slots'] = slot_count(git_dir)
        if slot:
            environment['DEWAWI_TEST_SLOT'] = str(slot)
        else:
            environment.pop('DEWAWI_TEST_SLOT', None)  # an exclusive run started from within a slot run holds no slot
        print(f'run: {" ".join(command)} at {result["commit"][:8]} in {copy}' + (f' (pilot slot {slot})' if slot else ''), file=sys.stderr, flush=True)

        ctypes.CDLL(None, use_errno=True).prctl(36, 1, 0, 0, 0)  # PR_SET_CHILD_SUBREAPER, see Run
        usage = resource.getrusage(resource.RUSAGE_CHILDREN)
        began = time.monotonic()
        # The copy may have changed while the run waited; the log names the state that is tested.
        result['fingerprint'] = fingerprint(copy, command, environment)
        result['began_at'] = round(time.time(), 1)
        try:
            suite = subprocess.Popen(command, cwd=copy, env=environment, start_new_session=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
        except OSError as error:
            result['exit'] = 126
            print(f'run: cannot start {program}: {error}', file=sys.stderr, flush=True)
            return 126
        reader = threading.Thread(target=relay, args=(suite.stdout, args.log, marks), daemon=True)
        reader.start()
        run = Run(suite.pid, before | {run_dir.name})
        watcher = threading.Thread(target=run.watch, args=(run_dir,), daemon=True)
        watcher.start()
        steps = [(began + args.timeout, signal.SIGINT, 'time limit'), (None, signal.SIGTERM, ''), (None, signal.SIGKILL, '')]
        stopped = ''
        while suite.poll() is None:
            if steps and (interrupted.is_set() or time.monotonic() >= steps[0][0]):
                deadline, sig, reason = steps.pop(0)
                stopped = stopped or (reason if deadline and not interrupted.is_set() else 'interrupted')
                suite.send_signal(sig)
                if steps:
                    steps[0] = (time.monotonic() + args.grace, *steps[0][1:])
                interrupted.clear()
            time.sleep(0.2)
        result['exit'] = suite.returncode
        result['stopped'] = stopped or None
        result['suite_s'] = round(time.monotonic() - began, 1)
        result['ended_at'] = round(time.time(), 1)
        after = resource.getrusage(resource.RUSAGE_CHILDREN)
        result['cpu_s'] = round(after.ru_utime + after.ru_stime - usage.ru_utime - usage.ru_stime, 1)
        result['written_mb'] = round((after.ru_oublock - usage.ru_oublock) * 512 / 2**20)
        run.stop.set()
        watcher.join()
        result['leftover_processes'] = run.stop_all()
        reader.join(30)
        result['peak_pss_mb'] = round(run.peak_pss / 1024)
        result['peak_processes'] = run.peak_procs
        result['processes_seen'] = len(run.known)
        result['peak_disk_mb'] = round(run.peak_disk / 2**20)
        if run.low_memory is not None:
            result['low_memory_mb'] = round(run.low_memory / 2**20)
            result['low_tmp_free_mb'] = round(run.low_tmp / 2**20)
    except KeyboardInterrupt:
        result['stopped'] = 'interrupted'
        if run:
            result['leftover_processes'] = run.stop_all()
    finally:
        queue.leave()
        for handle in handles:
            handle.close()
        left = sorted(path for path in (run.dirs if run else ()) if path.exists())
        result['leftover_dirs'] = [str(path) for path in left]
        result['browser_tmp_left'] = len(list((run_dir / 't').glob('*'))) if (run_dir / 't').is_dir() else 0
        if not keep:
            for path in left + [run_dir]:
                shutil.rmtree(path, ignore_errors=True)
        result['kept'] = keep
        result['marks'] = marks
        if marks['format']:
            result['closing'] = marks['format']
        if marks['checks'] is not None:
            result['checks'] = marks['checks']
        result['status'], code = ('PASS', 0) if result.get('reused_from') else rating(result, marks)
        if result.get('reused_from'):
            # A taken over result is no run: it goes to its own log, which names the run it relies on.
            with (git_dir / REUSE_LOG).open('a') as log:
                fcntl.flock(log, fcntl.LOCK_EX)
                log.write(json.dumps({key: result[key] for key in ('command', 'commit', 'fingerprint', 'reused_run', 'reused_from', 'reused_commit', 'at', 'checks', 'priority', 'pilot')}) + '\n')
        if args.report:
            with args.report.open('a') as report:
                report.write(json.dumps(result) + '\n')
        if 'began_at' in result:
            result.setdefault('ended_at', round(time.time(), 1))
            with (git_dir / RUN_LOG).open('a') as log:
                fcntl.flock(log, fcntl.LOCK_EX)
                log.write(json.dumps({key: value for key, value in result.items() if key not in ('run_dir', 'kept', 'marks')}) + '\n')
        summary = result['status'] + ': ' + ', '.join(f'{key} {result[key]}' for key in ('exit', 'stopped', 'lock_wait_s', 'suite_s', 'cpu_s', 'peak_pss_mb', 'peak_processes', 'processes_seen', 'written_mb', 'peak_disk_mb', 'leftover_processes', 'browser_tmp_left', 'closing', 'checks', 'reused_run', 'mariadb') if result.get(key) is not None)
        print(f'run: {summary}; leftover directories {len(left)}' + (' (removed)' if left and not keep else ''), file=sys.stderr, flush=True)
    return code


if __name__ == '__main__':
    sys.exit(main())
