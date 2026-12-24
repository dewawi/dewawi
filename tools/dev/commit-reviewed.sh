#!/bin/sh
# Commit a reviewed patch in the shared checkout (AGENTS.md, Git; tests/README.md#commit-lock).
#
#   commit-reviewed.sh --patch FILE --sha256 HEX --base REV --class R1|R2|R3 --approval TEXT --session ID
#                      --message-file FILE --path P [--path P ...]
#                      [--reviewed FILE --rebased-sha256 HEX [--patch-id HEX]]
#
# --sha256 is the SHA-256 named in the approval and --base the commit the patch was reviewed on. Without --reviewed,
# --patch is the reviewed patch. With --reviewed (AGENTS.md, R1: rebase whose only conflict is in CHANGELOG.md),
# --reviewed is the reviewed patch, --patch its rebased form with --rebased-sha256; outside CHANGELOG.md both must
# have the same `git patch-id --verbatim`, and their CHANGELOG.md lines must be the same.
#
# The commit is HEAD plus exactly the patch: the tree is built in a private index, the shared index only receives
# `git apply --cached` of the same copy and must then hold that tree, and master moves by compare and swap from the
# HEAD read under the lock. Shared files need an open window of the session in the committed fenster.json of the
# coordination repository. The script never pushes, tags, merges, resets, rebases, checks out or stashes, runs no
# hooks and cannot amend. That the approval named this SHA-256 stays an organizational fact: the security session
# compares every commit with its approvals afterwards, helped by the log line in .git/dewawi-commit-reviewed.log.

# Fixed at installation: the checkout, the coordination repository and the committer identity.
REPO=/home/ai-dev/work/dewawi
COORD=/home/ai-dev/work/dewawi-coordination
AUTHOR_NAME=
AUTHOR_EMAIL=
LOCK_WAIT=540

# Start again with an empty environment: no GIT_*, LD_*, BASH_ENV, ENV or TMPDIR of the caller.
if [ "${COMMIT_REVIEWED_CLEAN:-}" != 1 ]; then
	exec /usr/bin/env -i PATH=/usr/bin:/bin HOME="${HOME:-/nonexistent}" LANG=C LC_ALL=C COMMIT_REVIEWED_CLEAN=1 /bin/sh "$0" "$@"
fi
set -eu
set -f
umask 077
die() { echo "commit-reviewed: $*" >&2; exit 1; }
envcount=$(/usr/bin/env | /usr/bin/grep -cv '^\(PATH\|HOME\|LANG\|LC_ALL\|COMMIT_REVIEWED_CLEAN\|PWD\|OLDPWD\)=') || true
[ "$envcount" = 0 ] || die "started with extra environment variables"
[ -n "$AUTHOR_NAME" ] && [ -n "$AUTHOR_EMAIL" ] || die "committer identity not configured in the script"
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 GIT_TERMINAL_PROMPT=0
GOPTS='-c core.hooksPath=/dev/null -c core.fsmonitor=false -c apply.whitespace=nowarn -c commit.gpgSign=false
-c apply.ignoreWhitespace=no -c gc.auto=0 -c maintenance.auto=false -c color.ui=never -c core.pager=cat -c core.quotepath=false -c diff.noprefix=false
-c diff.external= -c core.autocrlf=false -c core.safecrlf=false -c core.attributesFile=/dev/null'
g() { /usr/bin/git --no-pager --git-dir="$REPO/.git" --work-tree="$REPO" $GOPTS "$@"; }
gp() { GIT_INDEX_FILE=$1; export GIT_INDEX_FILE; shift; /usr/bin/git --no-pager --git-dir="$REPO/.git" --work-tree="$REPO" $GOPTS "$@"; st=$?; unset GIT_INDEX_FILE; return $st; }

# Shared paths: the single source for this script, tested against AGENTS.md (tests/dev/commit-reviewed.py).
# CHANGELOG.md is shared unless every hunk stays inside its Unreleased section; a path that matches no module pattern
# is shared as well (in doubt it is shared).
SHARED='index.php .htaccess application/Bootstrap.php application/cli/** application/plugins/**
application/controllers/** application/models/** application/services/** application/layouts/** application/views/**
configs/** library/** js/global.js js/editor.js js/record-documents.js js/documents.js js/media-picker.js js/tags.js
js/settings.js js/simpletreemenu.js js/calendar-reminders.js js/contacts.js css/ui.css css/document-context.css
css/media-picker.css css/documents.css languages/*/default/** languages/*/installer/** AGENTS.md README* docs/release-*
docs/upgrade-* tests/README.md install/** tools/migrations/** tools/updates/** tools/release/** tools/*.php tests/run.py
tests/infrastructure/** tests/library/bootstrap.php tests/library/fixtures.php tests/library/flow.py
tests/site/accessibility-http.py tests/shops/site_fixture.py tests/deletion/current-routes.json
tests/deletion/coverage.php tests/ui/** tests/translations/** tests/security/** composer.json composer.lock .github/**'
MODULE='application/modules/** js/*.js css/*.css languages/*/*/** tests/*/** docs/** tools/dev/**'
# Never committed through this script: its own files, permission settings, the version label and CI.
REFUSED='tools/dev/commit-reviewed.sh tools/dev/commit-reviewed.settings.json tools/dev/README.md tests/dev/commit-reviewed.py
tests/dev/commit-reviewed-permissions.py .claude/**
configs/version.php .github/**'

patch='' sha='' base='' class='' approval='' session='' msgfile='' reviewed='' rsha='' pid='' paths=''
while [ $# -gt 0 ]; do
	[ $# -ge 2 ] || die "missing value for $1"
	case $1 in
		--patch) patch=$2 ;; --sha256) sha=$2 ;; --base) base=$2 ;; --class) class=$2 ;; --approval) approval=$2 ;;
		--session) session=$2 ;; --message-file) msgfile=$2 ;; --reviewed) reviewed=$2 ;; --rebased-sha256) rsha=$2 ;;
		--patch-id) pid=$2 ;;
		--path)
			case $2 in
				''|-*|/*|*[!A-Za-z0-9._/@+-]*|*..*|*//*|*/|.git|.git/*|*/.git|*/.git/*) die "unsupported path: $2" ;;
			esac
			paths="$paths$2
" ;;
		*) die "unknown option $1" ;;
	esac
	shift 2
done
[ -n "$patch" ] && [ -n "$sha" ] && [ -n "$base" ] && [ -n "$class" ] && [ -n "$approval" ] && [ -n "$session" ] &&
	[ -n "$msgfile" ] && [ -n "$paths" ] || die "usage: see the header of the script"
hex() { case $2 in *[!0-9a-f]*) die "$1 must be lowercase hex" ;; esac; [ ${#2} -eq "$3" ] || die "$1 must have $3 hex digits"; }
hex --sha256 "$sha" 64
case $base in *[!0-9a-f]*) die "--base must be a commit id" ;; esac
[ ${#base} -ge 7 ] && [ ${#base} -le 40 ] || die "--base must be a commit id"
case $class in R1|R2|R3) ;; *) die "--class must be R1, R2 or R3" ;; esac
case $session in *[!A-Za-z0-9_-]*) die "unsupported session id" ;; esac
case $approval in *[!A-Za-z0-9\ .,:/_#@+-]*) die "--approval may hold letters, digits, spaces and .,:/_#@+-" ;; esac
[ ${#approval} -le 200 ] || die "--approval is longer than 200 characters"
if [ -n "$reviewed" ]; then hex --rebased-sha256 "$rsha" 64; [ -z "$pid" ] || hex --patch-id "$pid" 40
else [ -z "$rsha" ] && [ -z "$pid" ] || die "--rebased-sha256 and --patch-id need --reviewed"; fi

# Private copies: the SHA-256 is taken from them and only they are used afterwards.
work=$(/usr/bin/mktemp -d /tmp/commit-reviewed.XXXXXXXX)
wtmp=''
trap '/usr/bin/rm -rf "$work" ${wtmp:+"$wtmp"}' EXIT
trap '/usr/bin/rm -rf "$work" ${wtmp:+"$wtmp"}; exit 1' INT TERM HUP
for f in "$patch" "$msgfile" ${reviewed:+"$reviewed"}; do [ -f "$f" ] && [ -r "$f" ] || die "cannot read $f"; done
/usr/bin/cp -- "$patch" "$work/patch"
# pause: after-copy
/usr/bin/cp -- "$msgfile" "$work/msg"
[ -z "$reviewed" ] || /usr/bin/cp -- "$reviewed" "$work/reviewed"
sum() { s=$(/usr/bin/sha256sum "$1"); echo "${s%% *}"; }
if [ -n "$reviewed" ]; then
	got=$(sum "$work/reviewed"); [ "$got" = "$sha" ] || die "SHA-256 of --reviewed is $got, not --sha256"
	got=$(sum "$work/patch"); [ "$got" = "$rsha" ] || die "SHA-256 of --patch is $got, not --rebased-sha256"
else
	got=$(sum "$work/patch"); [ "$got" = "$sha" ] || die "SHA-256 of --patch is $got, not --sha256"
fi
printf '%s' "$paths" | /usr/bin/sort -u >"$work/given"

PY='/usr/bin/python3 -I -S'
# Commit message (AGENTS.md, Git): short English lowercase subject, no prefix, no trailers, no attribution.
$PY - "$work/msg" <<'EOF'
import re, sys
def fail(m): sys.exit('commit-reviewed: message: ' + m)
raw = open(sys.argv[1], 'rb').read()
if b'\0' in raw or b'\r' in raw: fail('contains NUL or CR')
try: text = raw.decode('utf-8')
except UnicodeDecodeError: fail('is not UTF-8')
lines = text.rstrip('\n').split('\n')
subject = lines[0]
if not subject or subject != subject.strip(): fail('subject is empty or has surrounding spaces')
if len(subject) > 72: fail('subject longer than 72 characters')
if not re.match(r'[a-z0-9`]', subject): fail('subject must start in lowercase')
if subject.endswith('.'): fail('subject ends with a period')
if re.match(r'[a-z]+(\([^)]*\))?!?: ', subject): fail('no conventional commit prefix')
if len(lines) > 1 and lines[1] != '': fail('second line must be empty')
for line in lines:
    if re.match(r'(?i)[a-z-]+-by:', line) or re.search(r'(?i)claude\.ai/|generated (with|by) |\U0001f916', line):
        fail('no trailers, attribution or session links: ' + line)
open(sys.argv[1], 'w', encoding='utf-8').write('\n'.join(lines) + '\n')
EOF

# Index entries (mode, object, stage, path) equal to HEAD: no staged change, intent-to-add or conflict.
index_is() { # $1 tree
	g ls-files -s -z >"$work/ls-files"
	g ls-tree -r -z --full-tree "$1" >"$work/ls-tree"
	$PY - "$work/ls-files" "$work/ls-tree" <<'EOF'
import sys
index = sorted(e for e in open(sys.argv[1], 'rb').read().split(b'\0') if e)
tree = []
for e in open(sys.argv[2], 'rb').read().split(b'\0'):
    if e:
        meta, path = e.split(b'\t', 1)
        mode, _type, obj = meta.split(b' ')
        tree.append(b'%s %s 0\t%s' % (mode, obj, path))
sys.exit(0 if index == sorted(tree) else 1)
EOF
}

for f in "$REPO/.git/dewawi-commit.lock" "$REPO/.git/dewawi-commit-reviewed.log"; do [ ! -L "$f" ] || die "$f is a symlink"; done
exec 9>>"$REPO/.git/dewawi-commit.lock"
/usr/bin/flock -w "$LOCK_WAIT" 9 || die "commit lock not acquired within $LOCK_WAIT s"
# pause: after-lock
# Filter and diff drivers of a repository configuration would run commands inside this allowed call. No step below
# converts working tree content, so this check under the lock is an additional guard.
for r in "$REPO" "$COORD"; do
	drivers=$(/usr/bin/git --no-pager --git-dir="$r/.git" $GOPTS config --get-regexp '^(filter\.|(diff|merge)\..+\.(textconv|command|driver)$)') || drivers=''
	[ -z "$drivers" ] || die "$r/.git/config defines filter or diff drivers; remove them first: ${drivers%%
*}"
done

# --- locked from here to the finished commit ---
ref=$(g symbolic-ref -q HEAD) || die "HEAD is not a branch"
[ "$ref" = refs/heads/master ] || die "HEAD is not master"
for s in MERGE_HEAD CHERRY_PICK_HEAD REVERT_HEAD rebase-merge rebase-apply sequencer BISECT_LOG; do
	[ ! -e "$REPO/.git/$s" ] || die "a $s operation is in progress"
done
head=$(g rev-parse --verify -q refs/heads/master^{commit}) || die "no master commit"
basefull=$(g rev-parse --verify -q "$base^{commit}") || die "unknown --base $base"
g merge-base --is-ancestor "$basefull" "$head" || die "--base is not master or an ancestor of it"
index_is "$head" || die "index not empty: it holds changes of another session; nothing was changed"

# The reviewed patch on its base, then the commit tree T on HEAD, both in private indexes.
reviewedfile=$work/patch
[ -z "$reviewed" ] || reviewedfile=$work/reviewed
gp "$work/bindex" read-tree "$basefull"
gp "$work/bindex" apply --cached "$reviewedfile" 2>"$work/err" ||
	{ /usr/bin/cat "$work/err" >&2; die "the reviewed patch does not apply to --base"; }
gp "$work/index" read-tree "$head"
gp "$work/index" apply --cached "$work/patch" 2>"$work/err" ||
	{ /usr/bin/cat "$work/err" >&2; die "the patch does not apply to master without conflict; rebase it and get a new review"; }
tree=$(gp "$work/index" write-tree)
headtree=$(g rev-parse "$head^{tree}")

# Rebase whose only conflict is in CHANGELOG.md: bound to the trees (AGENTS.md, R1), not to the patch text.
if [ -n "$reviewed" ]; then
	basetree=$(g rev-parse "$basefull^{tree}")
	rtree=$(gp "$work/bindex" write-tree)
	for pair in "r $basetree $rtree" "n $headtree $tree"; do
		set -- $pair
		g diff-tree -p --no-renames --full-index --no-ext-diff --no-textconv "$2" "$3" -- . ':(exclude)CHANGELOG.md' >"$work/$1.code"
		g patch-id --verbatim <"$work/$1.code" >"$work/$1.id"
		g diff-tree -p -U0 --no-renames --full-index --no-ext-diff --no-textconv "$2" "$3" -- CHANGELOG.md >"$work/$1.cl"
	done
	rid=$(/usr/bin/cut -c1-40 "$work/r.id") nid=$(/usr/bin/cut -c1-40 "$work/n.id")
	[ -n "$rid" ] || die "the reviewed patch has no code diff outside CHANGELOG.md"
	[ "$rid" = "$nid" ] || die "code patch-id changed: reviewed $rid, rebased ${nid:-none}; a new review is needed"
	[ -z "$pid" ] || [ "$pid" = "$rid" ] || die "--patch-id differs from the reviewed code patch-id $rid"
	$PY - "$work/r.cl" "$work/n.cl" <<'EOF'
import sys
from collections import Counter
def lines(path):
    body = open(path, 'rb').read().split(b'\n@@', 1)
    return Counter(l for l in (body[1].split(b'\n') if len(body) > 1 else []) if l[:1] in (b'+', b'-'))
if lines(sys.argv[1]) != lines(sys.argv[2]):
    sys.exit('commit-reviewed: CHANGELOG.md lines of the rebased patch differ from the reviewed patch')
EOF
fi

# Changed paths and modes from the trees: exactly the given paths, no symlinks or gitlinks.
g diff-tree -r --no-renames --raw -z "$headtree" "$tree" >"$work/raw"
$PY - "$work" "$SHARED" "$MODULE" "$REFUSED" <<'EOF'
import re, sys
work, shared, module, refused = sys.argv[1:5]
def fail(m): sys.exit('commit-reviewed: ' + m)
parts = open(work + '/raw', 'rb').read().split(b'\0')
paths = []
for meta, path in zip(parts[0::2], parts[1::2]):
    if not meta:
        continue
    old, new = meta[1:].split(b' ')[:2]
    p = path.decode('utf-8', 'surrogateescape')
    if old in (b'120000', b'160000') or new in (b'120000', b'160000'): fail(p + ': symlinks and submodules are not committed by this script')
    paths.append(p)
if not paths: fail('the patch changes nothing')
given = open(work + '/given').read().split('\n')[:-1] if open(work + '/given').read() else []
if sorted(set(paths)) != given:
    fail('the patch paths differ from --path: given %s, patch %s' % (sorted(set(given) - set(paths)), sorted(set(paths) - set(given))))
def regex(glob):
    return re.compile(''.join('.*' if s == '**' else '[^/]*' if s == '*' else re.escape(s) for s in re.split(r'(\*\*|\*)', glob)) + '$')
match = lambda patterns, p: any(regex(g).match(p) for g in patterns.split())
for p in paths:
    if match(refused, p): fail(p + ' needs the separate approval of the user and is not committed by this script')
open(work + '/touched', 'w').write(''.join(p + '\n' for p in sorted(paths)))
open(work + '/shared', 'w').write(''.join(p + '\n' for p in sorted(paths) if p != 'CHANGELOG.md' and (match(shared, p) or not match(module, p))))
EOF

# CHANGELOG.md without a window only inside Unreleased, and it must pass the release notes check.
if /usr/bin/grep -qx CHANGELOG.md "$work/touched"; then
	g diff-tree -p -U0 --no-ext-diff --no-textconv "$headtree" "$tree" -- CHANGELOG.md >"$work/cl0"
	g cat-file blob "$head:CHANGELOG.md" >"$work/CHANGELOG.old" 2>/dev/null || : >"$work/CHANGELOG.old"
	g cat-file blob "$tree:CHANGELOG.md" >"$work/CHANGELOG.new" || die "CHANGELOG.md is deleted"
	g cat-file blob "$head:tools/release/github-notes.py" >"$work/github-notes.py" || die "tools/release/github-notes.py is missing at master"
	$PY "$work/github-notes.py" --check "--changelog=$work/CHANGELOG.new" >"$work/notes" 2>&1 ||
		{ /usr/bin/cat "$work/notes" >&2; die "CHANGELOG.md check failed"; }
	$PY - "$work" <<'EOF'
import re, sys
work = sys.argv[1]
old = open(work + '/CHANGELOG.old', encoding='utf-8').read().split('\n')
heads = [i + 1 for i, l in enumerate(old) if l.startswith('## ')]
def inside():
    if not heads or old[heads[0] - 1].strip() != '## Unreleased': return False
    start, end = heads[0], (heads[1] if len(heads) > 1 else len(old) + 1)
    for l in open(work + '/cl0', encoding='utf-8').read().split('\n'):
        m = re.match(r'@@ -(\d+)(?:,(\d+))? \+', l)
        if m:
            first, count = int(m.group(1)), int(m.group(2) or 1)
            # count 0 inserts after line `first`; changed lines must lie strictly between the two headings.
            if count == 0 and not start <= first < end: return False
            if count and not (start < first and first + count - 1 < end): return False
        elif l.startswith('-') and not l.startswith('---') and l[1:].startswith('#'): return False
        elif l.startswith('+') and not l.startswith('+++') and l[1:].startswith('## '): return False
    return True
if not inside():
    open(work + '/shared', 'a').write('CHANGELOG.md\n')
EOF
fi

# Windows for shared paths: only from the committed fenster.json of the coordination repository.
if [ -s "$work/shared" ]; then
	$PY - "$work" "$session" "$head" "$REPO" "$COORD" "$GOPTS" <<'EOF'
import datetime, json, re, subprocess, sys
work, session, head, repo, coord, gopts = sys.argv[1:7]
def fail(m): sys.exit('commit-reviewed: ' + m)
def git(where, *a):
    return subprocess.run(['/usr/bin/git', '--no-pager', '--git-dir=' + where + '/.git', '--work-tree=' + where, *gopts.split(), *a], capture_output=True, text=True)
need = open(work + '/shared').read().split()
if git(coord, 'rev-parse', '--verify', '-q', 'HEAD:fenster.json').returncode: fail('no committed fenster.json in %s (shared: %s)' % (coord, ', '.join(need)))
committed = git(coord, 'rev-parse', 'HEAD:fenster.json').stdout.strip()
indexed = git(coord, 'ls-files', '-s', '--', 'fenster.json').stdout.split()
if git(coord, 'hash-object', '--no-filters', '--', coord + '/fenster.json').stdout.strip() != committed or indexed[1:3] != [committed, '0']:
    fail('fenster.json has uncommitted changes; ask the release session')
try: data = json.loads(git(coord, 'show', 'HEAD:fenster.json').stdout)
except ValueError as e: fail('fenster.json is not valid JSON: %s' % e)
if not isinstance(data, dict) or data.get('version') != 1 or not isinstance(data.get('windows'), list): fail('fenster.json is not version 1')
now = datetime.datetime.now(datetime.timezone.utc)
def when(s):
    try: t = datetime.datetime.fromisoformat(str(s).replace('Z', '+00:00'))
    except ValueError: return None
    return t if t.tzinfo else None
for p in need:
    ok = []
    for w in data['windows']:
        if not isinstance(w, dict) or w.get('status') != 'open' or w.get('session') != session or p not in (w.get('paths') or []): continue
        opened, expires = when(w.get('opened')), when(w.get('expires'))
        if not opened or not expires or opened > now or expires <= now: continue
        base = str(w.get('base', ''))
        if not re.fullmatch(r'[0-9a-f]{7,40}', base) or git(repo, 'merge-base', '--is-ancestor', base, head).returncode: continue
        own = {git(repo, 'rev-parse', '--verify', '-q', str(c) + '^{commit}').stdout.strip() for c in (w.get('commits') or [])}
        foreign = [c for c in git(repo, 'rev-list', base + '..' + head, '--', p).stdout.split() if c not in own]
        if foreign: fail('%s changed since the base of window %s by %s; ask the release session' % (p, w.get('id'), foreign[0][:12]))
        ok.append(str(w.get('id')))
    if not ok: fail('%s is shared and has no open, unexpired window of session %s in fenster.json' % (p, session))
    print('commit-reviewed: %s in window %s' % (p, ', '.join(ok)))
EOF
fi

# The working tree of the own paths holds the result already, or all of them still equal HEAD.
state=''
while IFS= read -r p; do
	want=$(g rev-parse -q --verify "$tree:$p" 2>/dev/null) || want=''
	old=$(g rev-parse -q --verify "$head:$p" 2>/dev/null) || old=''
	if [ -f "$REPO/$p" ] && [ ! -L "$REPO/$p" ]; then have=$(g hash-object --no-filters -- "$REPO/$p"); elif [ -e "$REPO/$p" ] || [ -L "$REPO/$p" ]; then die "$p is not a regular file"; else have=''; fi
	if [ "$have" = "$want" ]; then s=result; elif [ "$have" = "$old" ]; then s=head
	else die "$p in the working tree is neither master nor the patch result; another session may be editing it"; fi
	[ -z "$state" ] || [ "$state" = "$s" ] || die "some own paths hold the patch result and others do not; finish the working tree first"
	state=$s
done <"$work/touched"
# Write the own paths from T without git apply, so no filter or attribute applies to them.
# pause: before-write
if [ "$state" = head ]; then
	while IFS= read -r p; do
		d=$REPO
		rest=$p
		while [ "${rest#*/}" != "$rest" ]; do
			d=$d/${rest%%/*}; rest=${rest#*/}
			[ ! -L "$d" ] || die "$d is a symlink"
		done
		mode=$(g ls-tree "$tree" -- "$p")
		mode=${mode%% *}
		if [ -z "$mode" ]; then /usr/bin/rm -f -- "$REPO/$p"; continue; fi
		dir=$(/usr/bin/dirname -- "$REPO/$p")
		(umask 022 && /usr/bin/mkdir -p -- "$dir")
		[ ! -L "$dir" ] || die "$dir is a symlink"
		wtmp=$(/usr/bin/mktemp -- "$dir/.commit-reviewed.XXXXXXXX")
		g cat-file blob "$tree:$p" >"$wtmp"
		case $mode in 100755) /usr/bin/chmod 0755 "$wtmp" ;; *) /usr/bin/chmod 0644 "$wtmp" ;; esac
		/usr/bin/mv -fT -- "$wtmp" "$REPO/$p"
		wtmp=''
	done <"$work/touched"
fi
# pause: after-write
# Every own path now holds exactly T: a regular file with the checked blob, or nothing.
while IFS= read -r p; do
	want=$(g rev-parse -q --verify "$tree:$p" 2>/dev/null) || want=''
	if [ -L "$REPO/$p" ]; then die "$p is a symlink after writing; nothing was staged"; fi
	if [ -z "$want" ]; then [ ! -e "$REPO/$p" ] || die "$p still exists after writing; nothing was staged"; continue; fi
	[ -f "$REPO/$p" ] || die "$p is not a regular file after writing; nothing was staged"
	have=$(g hash-object --no-filters -- "$REPO/$p")
	[ "$have" = "$want" ] || die "$p does not hold the checked content after writing; nothing was staged"
done <"$work/touched"

# Shared index: the same copy, then it must hold T. Undo only the own entries, and only while the index is T.
undo() {
	if index_is "$tree" && g apply --cached -R "$work/patch" && index_is "$head"; then die "$1; the own entries were unstaged again"; fi
	die "$1; the index was left as it is, check it with git diff --cached"
}
# From staging to the moved master no signal splits the commit.
trap '' INT TERM HUP
# pause: before-stage
index_is "$head" || die "index changed while locked; nothing was staged"
g apply --cached "$work/patch" || die "the patch did not apply to the shared index; nothing was staged"
staged=$(g write-tree)
[ "$staged" = "$tree" ] || undo "the shared index does not hold the checked tree"

# pause: before-commit
subject=$(/usr/bin/head -n 1 "$work/msg")
new=$(GIT_AUTHOR_NAME=$AUTHOR_NAME GIT_AUTHOR_EMAIL=$AUTHOR_EMAIL GIT_COMMITTER_NAME=$AUTHOR_NAME GIT_COMMITTER_EMAIL=$AUTHOR_EMAIL \
	g commit-tree "$tree" -p "$head" -F "$work/msg") || undo "commit-tree failed"
g update-ref -m "commit-reviewed $class patch $sha: $subject" refs/heads/master "$new" "$head" || undo "master moved while locked, nothing committed"
now=$(g rev-parse refs/heads/master)
[ "$now" = "$new" ] || die "master is $now, not the new commit $new"
g diff --cached --quiet HEAD -- || die "the index differs from the new commit $new"
trap '/usr/bin/rm -rf "$work" ${wtmp:+"$wtmp"}; exit 1' INT TERM HUP

$PY - "$REPO/.git/dewawi-commit-reviewed.log" "$work/touched" "$session" "$class" "$approval" "$basefull" "$head" "$new" "$tree" "$sha" "$rsha" "${rid:-}" <<'EOF'
import datetime, json, sys
keys = ['session', 'class', 'approval', 'base', 'parent', 'commit', 'tree', 'sha256', 'rebased_sha256', 'code_patch_id']
line = {'time': datetime.datetime.now(datetime.timezone.utc).isoformat(timespec='seconds'), **dict(zip(keys, sys.argv[3:])),
        'paths': open(sys.argv[2]).read().split()}
open(sys.argv[1], 'a', encoding='utf-8').write(json.dumps(line) + '\n')
EOF
/usr/bin/flock -u 9
# --- unlocked ---

echo "commit:  $new"
echo "parent:  $head"
echo "base:    $basefull"
echo "tree:    $tree"
if [ -n "$reviewed" ]; then
	echo "reviewed sha256: $sha"
	echo "rebased sha256:  $rsha"
	echo "code patch-id:   $rid (git patch-id --verbatim without CHANGELOG.md)"
else
	echo "patch sha256:    $sha"
fi
echo "class:   $class ($approval)"
echo "subject: $subject"
