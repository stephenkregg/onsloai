#!/usr/bin/env bash
#
# Keeps this site (builder.onsloai.com) up to date with the newest ONSLO from GitHub.
# Run every 5 minutes by a cPanel cron job:
#
#   bash $HOME/builder.onsloai.com/bin/pull-update.sh
#
# Each run checks the builder-dist branch. If there is a new version it runs the database
# updates, then copies only the changed code files into this folder. .env, var/ and uploads are
# never touched. Nothing happens when there is nothing new.
#
# By hand:  bash bin/pull-update.sh --now   (prints what happens; installs even if nothing is new)
# History:  var/pull-update.log
#
set -u

TARGET="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SOURCE="${ONSLO_SOURCE:-$HOME/onslo-dist}"
REPO="${ONSLO_REPO:-https://github.com/stephenkregg/onsloai.git}"
BRANCH="${ONSLO_BRANCH:-builder-dist}"
LOG="$TARGET/var/pull-update.log"
STAMP="$TARGET/var/pull-update.installed"
LOCK="$TARGET/var/pull-update.lock"
NOW=0
[ "${1:-}" = "--now" ] && NOW=1

mkdir -p "$TARGET/var"

log() {
    local line
    line="$(date -u '+%Y-%m-%d %H:%M:%S') UTC  $*"
    printf '%s\n' "$line" >> "$LOG"
    [ "$NOW" = 1 ] && printf '%s\n' "$*"
    return 0
}

# One run at a time. A lock older than 30 minutes is from a run that was killed.
if ! mkdir "$LOCK" 2>/dev/null; then
    if [ -n "$(find "$LOCK" -maxdepth 0 -mmin +30 2>/dev/null)" ]; then
        rm -rf "$LOCK"
        mkdir "$LOCK" 2>/dev/null || exit 0
    else
        [ "$NOW" = 1 ] && echo "Another update is running. Try again in a minute."
        exit 0
    fi
fi
trap 'rm -rf "$LOCK"; if [ -f "$LOG" ]; then tail -n 500 "$LOG" > "$LOG.tmp" && mv "$LOG.tmp" "$LOG"; fi' EXIT

# Cron often has an older PHP first on its path; find PHP 8.2 or newer.
PHP=""
for candidate in "${ONSLO_PHP:-}" php /usr/local/bin/php \
    /opt/cpanel/ea-php84/root/usr/bin/php /opt/cpanel/ea-php83/root/usr/bin/php /opt/cpanel/ea-php82/root/usr/bin/php \
    /usr/local/bin/ea-php84 /usr/local/bin/ea-php83 /usr/local/bin/ea-php82; do
    [ -n "$candidate" ] || continue
    if "$candidate" -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);' >/dev/null 2>&1; then
        PHP="$candidate"
        break
    fi
done
if [ -z "$PHP" ]; then
    log "Not updated: no PHP 8.2 or newer found. In cPanel, set PHP 8.2+ (MultiPHP Manager), or put ONSLO_PHP=/path/to/php before bash in the cron line."
    exit 1
fi

GIT=""
for candidate in git /usr/bin/git /usr/local/bin/git /usr/local/cpanel/3rdparty/bin/git; do
    if command -v "$candidate" >/dev/null 2>&1; then
        GIT="$(command -v "$candidate")"
        break
    fi
done
if [ -z "$GIT" ]; then
    log "Not updated: git is not available on this hosting account."
    exit 1
fi
git() { "$GIT" "$@"; }

# Download (first time) or check for a newer version.
if [ ! -d "$SOURCE/.git" ]; then
    rm -rf "$SOURCE"
    if ! git clone --quiet --depth 1 --branch "$BRANCH" --single-branch "$REPO" "$SOURCE" >> "$LOG" 2>&1; then
        log "Not updated: could not download $REPO ($BRANCH) from GitHub."
        exit 1
    fi
elif ! git -C "$SOURCE" fetch --quiet --depth 1 origin "$BRANCH" >> "$LOG" 2>&1; then
    log "Not updated: could not reach GitHub. Will try again next run."
    exit 1
fi

NEW="$(git -C "$SOURCE" rev-parse "origin/$BRANCH" 2>/dev/null || git -C "$SOURCE" rev-parse HEAD)"
OLD="$(cat "$STAMP" 2>/dev/null || true)"
if [ "$NEW" = "$OLD" ] && [ "$NOW" = 0 ]; then
    exit 0
fi

git -C "$SOURCE" reset --quiet --hard "$NEW" >> "$LOG" 2>&1
git -C "$SOURCE" clean --quiet -fd -e var/ >> "$LOG" 2>&1

if OUTPUT="$("$PHP" "$SOURCE/bin/install-update.php" "$TARGET" 2>&1)"; then
    printf '%s\n' "$NEW" > "$STAMP"
    log "Version ${NEW:0:7}. $OUTPUT"
else
    log "Version ${NEW:0:7}. $OUTPUT"
    exit 1
fi
