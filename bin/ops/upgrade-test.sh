#!/usr/bin/env bash
set -euo pipefail

usage() {
    cat <<'EOF'
Test an upgrade locally on a copy of the production data, before a release is deployed.

Usage:
  bin/ops/upgrade-test.sh --from <ref> --to <ref> (--ssh <user@host> --remote-current <path> | --backup <dir>)

  --from              version that runs in production, e.g. v0.3.5-beta (tag)
  --to                version to test, e.g. origin/release/0.4-beta
  --ssh               server to create a fresh backup on; the backup is copied with bin/ops/pull-backups.sh
  --remote-current    current release on the server, relative to the home directory (e.g. www/current)
  --remote-backups    backup directory on the server, relative to the home directory (default: backups)
  --backup            restore this backup directory instead of creating a fresh one
  --local-backups     local directory for copied backups and the log (default: ~/Backups/ivena-stats-upgrade-test)

Runs in the local development environment of this checkout. On the server it only runs app:backup:create; every
other step runs against the local database, which the restore replaces. Steps:

  1. checks: clean checkout, the local DATABASE_URL (asks you to confirm it is local)
  2. fresh backup on the server and a checked copy (or --backup), optional backup of the local data
  3. checks out --from, restores the backup (asks first)
  4. pauses for the "Before the deploy" steps of docs/05-operations/upgrading.md of --to
  5. checks out --to on the branch upgrade-test and runs make upgrade-dev
  6. pauses for the worker (make consume) and the "After the deploy" steps of the same guide
  7. runs app:check:health, importmap:audit and composer audit

The version-specific steps stay in upgrading.md and are done by hand; the script lists their headings.
Output goes to the terminal and to a log file with the duration of every step.
EOF
}

args=("$@")
from=""
to=""
ssh_target=""
remote_current=""
remote_backups="backups"
backup=""
local_backups="${HOME}/Backups/ivena-stats-upgrade-test"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --from) from="${2:?--from needs a ref}"; shift 2 ;;
        --to) to="${2:?--to needs a ref}"; shift 2 ;;
        --ssh) ssh_target="${2:?--ssh needs user@host}"; shift 2 ;;
        --remote-current) remote_current="${2:?--remote-current needs a path}"; shift 2 ;;
        --remote-backups) remote_backups="${2:?--remote-backups needs a path}"; shift 2 ;;
        --backup) backup="${2:?--backup needs a directory}"; shift 2 ;;
        --local-backups) local_backups="${2:?--local-backups needs a directory}"; shift 2 ;;
        -h|--help) usage; exit 0 ;;
        *) echo "Unknown option: $1" >&2; usage >&2; exit 2 ;;
    esac
done

if [[ -z "$from" || -z "$to" ]]; then
    usage >&2
    exit 2
fi
if [[ -z "$backup" && ( -z "$ssh_target" || -z "$remote_current" ) ]]; then
    echo "Give --ssh and --remote-current for a fresh backup, or --backup for an existing one." >&2
    exit 2
fi

# The script checks out other versions of this repository, which changes or removes this file while it runs.
# Run a copy outside the checkout instead.
if [[ -z "${UPGRADE_TEST_COPY:-}" ]]; then
    root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
    copy="$(mktemp "${TMPDIR:-/tmp}/upgrade-test.XXXXXX")"
    cp "${BASH_SOURCE[0]}" "$copy"
    UPGRADE_TEST_COPY="$copy" UPGRADE_TEST_ROOT="$root" exec bash "$copy" "${args[@]}"
fi
trap 'rm -f "$UPGRADE_TEST_COPY"' EXIT
cd "$UPGRADE_TEST_ROOT"

if command -v symfony >/dev/null 2>&1; then console=(symfony console); else console=(php bin/console); fi

mkdir -p "$local_backups"
log="$local_backups/upgrade-test-$(date -u +%Y%m%dT%H%M%SZ).log"
exec > >(tee -a "$log") 2>&1

step_no=0
step() { step_no=$((step_no + 1)); printf '\n=== %s. %s  [%s]\n' "$step_no" "$1" "$(date '+%H:%M:%S')"; }
ask() {
    local answer
    read -r -p "$1 [y/N] " answer </dev/tty
    [[ "$answer" == y || "$answer" == Y ]]
}
pause() { read -r -p "$1 Press Enter to continue. " _ </dev/tty; }
timed() {
    local label="$1" start
    shift
    start=$(date +%s)
    "$@"
    echo ">>> ${label} took $(($(date +%s) - start)) s"
}
# Title of the newest section of the upgrade guide of --to (the guide lists the newest version first).
guide_section() {
    git show "$to:docs/05-operations/upgrading.md" | grep -m1 '^## ' | sed 's/^## //'
}
# Headings of that section whose title starts with the given words.
guide_steps() {
    git show "$to:docs/05-operations/upgrading.md" \
        | awk '/^## /{n++} n==1 && /^### /{print}' \
        | grep -E "^### ($1)" | sed 's/^### /  - /' || true
}

echo "Upgrade test ${from} -> ${to}, log: ${log}"
echo "Run by $(git config user.name 2>/dev/null || echo unknown) in $(pwd)"

step "Checks"
# Untracked files are fine; git checkout stops by itself when one of them would be overwritten.
if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
    echo "The checkout has uncommitted changes. Commit or stash them first:" >&2
    git status --short --untracked-files=no >&2
    exit 1
fi
git fetch --quiet origin --tags
git rev-parse --verify -q "${from}^{commit}" >/dev/null || { echo "Unknown ref: ${from}" >&2; exit 1; }
git rev-parse --verify -q "${to}^{commit}" >/dev/null || { echo "Unknown ref: ${to}" >&2; exit 1; }
start_ref="$(git symbolic-ref --quiet --short HEAD || git rev-parse HEAD)"
"${console[@]}" debug:dotenv 2>/dev/null | grep -E '^ *DATABASE_URL' | head -1 || true
ask "Is this DATABASE_URL your LOCAL development database? The restore replaces its content." || exit 1

step "Production backup"
if [[ -z "$backup" ]]; then
    # app:backup:create only reads the data; it writes the backup to the backup directory on the server. BACKUP_DIR
    # works in every version; the option is --target-dir before v0.4-beta and --output-dir since.
    timed "Backup on the server" ssh "$ssh_target" \
        "cd ${remote_current} && BACKUP_DIR=\$HOME/${remote_backups} php bin/console app:backup:create --env=prod --no-interaction"
    # Copies without deleting on the server; local copies older than 90 days in --local-backups are deleted.
    timed "Copy and checksum check" bin/ops/pull-backups.sh --from "${ssh_target}:${remote_backups}" --to "$local_backups"
    backup="$(find "$local_backups" -maxdepth 1 -type d -name 'ivena-stats-full-*' | sort | tail -1)"
fi
[[ -f "$backup/manifest.json" ]] || { echo "No manifest.json in ${backup}." >&2; exit 1; }
echo "Backup: ${backup}"
if ask "Back up the current local data first (make backup)?"; then
    timed "Local backup" make backup
fi

step "Restore on ${from}"
git checkout --quiet --detach "$from"
timed "composer install" composer install --no-interaction
"${console[@]}" cache:clear
pause "Stop the Messenger worker of this checkout (the restore refuses to run while messages wait)."
timed "Restore" make backup-restore BACKUP="$backup"
"${console[@]}" cache:clear

step "Before the deploy"
echo "Open docs/05-operations/upgrading.md of ${to}, section \"$(guide_section)\"; its introduction gives the order."
echo "Do the steps before the deploy now, on ${from}, for example:"
guide_steps 'Before the deploy'
echo "Start the application if a step needs the admin (for example: symfony serve -d)."
pause "Done?"

step "Deploy: ${to}"
git checkout --quiet -B upgrade-test "$to"
git log -1 --oneline
timed "make upgrade-dev" make upgrade-dev
"${console[@]}" doctrine:migrations:status | grep -E 'Executed|New' || true
"${console[@]}" app:research:grant-export-access --apply || true

step "After the deploy"
echo "Start the worker in a second terminal: make consume"
echo "Then do the steps after the deploy from the same section \"$(guide_section)\", in the order of its introduction:"
guide_steps 'Deploy|After the deploy|Optional|Console commands'
pause "Done, and the queues are empty (${console[*]} messenger:stats)?"
"${console[@]}" messenger:stats || true

step "Checks"
"${console[@]}" app:check:health || true
"${console[@]}" importmap:audit || true
composer audit || true

step "Done"
echo "Check the application in the browser. Durations: lines starting with '>>>' in ${log}."
echo "The log can contain hospital names and import ids; summarise it, do not paste it into public issues."
echo "Back to where you started: git checkout ${start_ref} (the branch upgrade-test can be deleted)."
