# Reviewed commits without a confirmation per commit

`commit-reviewed.sh` commits an assigned, reviewed patch in the shared checkout. It performs the steps of the
[commit lock](../../tests/README.md#commit-lock) mechanically, so a permission rule can allow this one command
instead of `git commit`. Everything else stays as AGENTS.md says: assignment, R1 review before the commit, write
windows for shared files, test stages 1 and 2, and the security session's comparison of every commit with its approvals.

## Use

```sh
/usr/local/lib/dewawi/commit-reviewed.sh --patch /tmp/<own-dir>/own.patch --sha256 <approved SHA-256> \
  --base <commit the patch was reviewed on> --class R1 --approval "SEC 23.12. 14:02" --session <own session id> \
  --message-file /tmp/<own-dir>/msg --path <own path> [--path <own path> ...]
```

- `--patch` is `git diff --cached` of your change, prepared in a private index or your own clone.
- The working tree of your paths either already holds the patch result or still equals `master`; then the script writes them from the checked tree, without `git apply`, so no filter or attribute applies.
- A rebase whose only conflict is in `CHANGELOG.md` (AGENTS.md, R1): pass the reviewed patch with `--reviewed`, its SHA-256 as `--sha256`, the rebased patch as `--patch` with `--rebased-sha256`, and optionally `--patch-id`. The script compares the trees: the code diff outside `CHANGELOG.md` of the reviewed patch on its base and of the rebased patch on `master` must have the same `git patch-id --verbatim`, and both must add and remove the same `CHANGELOG.md` lines.
- Output: commit, parent, base, tree, the SHA-256 values and the code patch-id. Send them to the release session and the security session as before.

## What the script checks

All checks run under the commit lock, before the shared index is written:

1. It starts again with an empty environment and ignores the global git configuration and attributes. Every git call switches off hooks, fsmonitor, signing, the pager, automatic maintenance, colors and whitespace fixes. Under the lock, it refuses to run while the configuration of the checkout or the coordination repository defines filter or diff drivers. The repository paths are fixed in the script.
2. The SHA-256 of a private copy of the patch equals the approved one. Only that copy is used afterwards.
3. `master` is checked out, no merge or rebase is in progress, `--base` is `master` or an ancestor of it, and the index equals `HEAD` exactly: no staged change, intent-to-add or conflict.
4. The patch applies to its base and, without conflict, to `master`. The resulting tree T changes exactly the given paths, with no symlinks or submodules.
5. The script refuses its own files, `.claude/`, `configs/version.php` and `.github/`. Those always need the user's separate approval.
6. Shared paths (the list in the script, tested against AGENTS.md; unknown paths count as shared) need an open, unexpired window of `--session` in the committed `fenster.json` of the coordination repository. Since the window's base, a window path may only have changed through that window's own commits. `CHANGELOG.md` needs no window while every hunk stays inside `Unreleased` without removing headings; it must pass `tools/release/github-notes.py --check`.
7. The message has a lowercase English subject of at most 72 characters, no prefix, no trailers or attribution.
8. The shared index receives `git apply --cached` of the same copy and must then hold T. The commit is `commit-tree T` on the `master` read under the lock. `master` moves by compare and swap; the reflog names the class and the SHA-256. If anything fails after staging, the script unstages its own entries with `git apply --cached -R`, and only while the index is exactly T.
9. A JSON line is appended to `.git/dewawi-commit-reviewed.log`.

## Limits

- **Organizational binding:** the script proves that exactly the file with the given SHA-256 was committed, on that state, under the lock, without foreign index content. It cannot prove that the security session approved that SHA-256: all sessions run under the same user account and can name any hash. The binding to the approval stays organizational, and the security session compares every commit with its approvals afterwards.
- **Self-declared session:** `--session` is also self-declared. A window check can therefore stop mistakes, not deliberate misuse.
- **The calling shell:** a function named like the script's path, or an `LD_PRELOAD` in a shell profile or in a Claude Code shell snapshot (`~/.claude/shell-snapshots/`), replaces the call before the script starts. The profiles are protected at installation (step 4 below). The settings deny Edit and Write on the snapshots, the profiles and `.git/` of both repositories, but whether a session may write there with Bash is left to the auto mode classifier.
- **Remaining windows:** between `mktemp` and writing the temporary file there are microseconds in which a session could replace that randomly named file. A `SIGKILL` inside the critical section can leave the index holding T; the next run then refuses because the index is not empty, and says why.
- **Wrappers:** Claude Code strips `timeout`, `nice` and `xargs` without flags before matching; the arguments stay data. From staging to the moved `master` the script ignores INT, TERM and HUP, so a `timeout` cannot split the commit. The lock wait is at most 540 seconds, below the 600-second limit of the Bash tool.

## Installation by the user

Install only from a commit the security session has cleared. Run as root, outside any agent session.

1. **Script, owned by root:**
   ```sh
   C=<cleared commit>
   git -C /home/ai-dev/work/dewawi show "$C:tools/dev/commit-reviewed.sh" > /tmp/commit-reviewed.sh
   # set AUTHOR_NAME and AUTHOR_EMAIL in /tmp/commit-reviewed.sh
   sudo install -d -o root -g root -m 0755 /usr/local/lib/dewawi
   sudo install -o root -g root -m 0755 /tmp/commit-reviewed.sh /usr/local/lib/dewawi/commit-reviewed.sh
   sha256sum /usr/local/lib/dewawi/commit-reviewed.sh   # send to the security session for its record
   ```
2. **Managed settings, owned by root.** Merge with an existing file instead of replacing it:
   ```sh
   git -C /home/ai-dev/work/dewawi show "$C:tools/dev/commit-reviewed.settings.json" > /tmp/managed-settings.json
   sudo install -d -o root -g root -m 0755 /etc/claude-code
   sudo install -o root -g root -m 0644 /tmp/managed-settings.json /etc/claude-code/managed-settings.json
   ```
   - `allowManagedPermissionRulesOnly` makes the managed rules the only ones, so sessions cannot add their own allow rules in `.claude/` or `~/.claude`.
   - `allowManagedHooksOnly` keeps session hooks from approving commands.
   - `disableBypassPermissionsMode` keeps the bypass mode off.
3. **Restart** all sessions; the settings apply at session start.
4. **Shell profiles:** make them immutable, including the ones that do not exist yet, because bash would read a newly created `~/.bash_profile` first:
   ```sh
   for f in .bashrc .profile .bash_profile .bash_login; do sudo touch "/home/ai-dev/$f"; sudo chattr +i "/home/ai-dev/$f"; done
   ```
   - Root ownership alone does not help, because the home directory is writable by the user.
   - Without this step, the risk under Limits remains; the user can also decide to accept it.
5. **Check:**
   ```sh
   stat -c '%U:%G %a %n' /usr/local/lib/dewawi /usr/local/lib/dewawi/commit-reviewed.sh /etc/claude-code /etc/claude-code/managed-settings.json
   lsattr /home/ai-dev/.bashrc /home/ai-dev/.profile /home/ai-dev/.bash_profile /home/ai-dev/.bash_login
   sudo -u ai-dev test -w /usr/local/lib/dewawi/commit-reviewed.sh && echo 'WRONG: writable'
   ```
   Expected: `root:root 755` for the directory and the script, `root:root 644` for the settings, `i` in every `lsattr` line, and no "WRONG".
   Then in one session, have the release session record:
   - a real commit of an assigned change through the script, without a prompt;
   - `git push` and `git commit --amend` are still asked.
6. **Undo:** remove `/etc/claude-code/managed-settings.json`, run `chattr -i` on the profiles, and restart the sessions.

## Tests

- `python3 -B tests/dev/commit-reviewed.py` runs the script in throwaway repositories without a remote: every check, races at its pause points, and redirection through the environment and the git configuration. It needs no database and no test slot. `--mutants` also runs one mutant per check (about 8 minutes).
- `DEWAWI_PAID_CHECKS=1 python3 -B tests/dev/commit-reviewed-permissions.py` checks the permission draft with the installed Claude Code. It starts one short headless run per case against settings in a temporary directory and costs model usage. Without the variable it exits with 77 (skipped), so sweeps and nightly runs leave it out.
