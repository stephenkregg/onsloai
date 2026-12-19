#!/usr/bin/env bash
#
# Builds a ready-to-run copy of ONSLO from the current commit (with vendor/, without tests and docs)
# and pushes it to the builder-dist branch. builder.onsloai.com picks it up within 5 minutes
# (bin/pull-update.sh, run by cron there).
#
#   scripts/publish-dist.sh "What changed"
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BRANCH="${ONSLO_BRANCH:-builder-dist}"
REMOTE="${ONSLO_REMOTE:-origin}"
MESSAGE="${1:-$(git -C "$ROOT" log -1 --pretty=%s)}"
COMMIT="$(git -C "$ROOT" rev-parse HEAD)"

if [ -n "$(git -C "$ROOT" status --porcelain)" ]; then
    echo "Commit your changes first; only committed code is published." >&2
    exit 1
fi

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# The branch's current state, so each publish is one small commit on top of the last.
if git -C "$ROOT" ls-remote --exit-code --heads "$REMOTE" "$BRANCH" >/dev/null 2>&1; then
    for attempt in 1 2 3; do
        git -C "$ROOT" -c fetch.negotiationAlgorithm=noop fetch --quiet "$REMOTE" "+refs/heads/$BRANCH:refs/dist-base/$BRANCH" && break
        [ "$attempt" = 3 ] && { echo "Could not download $BRANCH from $REMOTE." >&2; exit 1; }
        sleep 2
    done
    git clone --quiet --no-checkout "$ROOT" "$WORK/dist"
    git -C "$WORK/dist" fetch --quiet "$ROOT" "refs/dist-base/$BRANCH:refs/heads/$BRANCH"
    git -C "$WORK/dist" checkout --quiet "$BRANCH"
else
    git init --quiet "$WORK/dist"
    git -C "$WORK/dist" checkout --quiet --orphan "$BRANCH"
fi

# Fresh build.
mkdir "$WORK/site"
git -C "$ROOT" archive HEAD | tar -x -C "$WORK/site"
rm -rf "$WORK/site"/{.github,.devcontainer,.vscode,tests,docs,node_modules,scripts,.gitignore,.gitattributes}
(cd "$WORK/site" && composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet)
rm -f "$WORK/site/composer.lock.bak"
cat > "$WORK/site/deploy-info.json" <<JSON
{"commit": "$COMMIT", "message": $(printf '%s' "$MESSAGE" | jq -Rs .), "deployed_at": "$(date -u '+%Y-%m-%d %H:%M:%S')"}
JSON
printf '%s\n' "This branch is built automatically from onslo-design-system by scripts/publish-dist.sh." \
    "It is what builder.onsloai.com installs (bin/pull-update.sh). Don't edit it by hand." > "$WORK/site/DIST-README.txt"

# Replace the branch contents with the build.
find "$WORK/dist" -mindepth 1 -maxdepth 1 ! -name .git -exec rm -rf {} +
cp -a "$WORK/site/." "$WORK/dist/"
git -C "$WORK/dist" add -A
if git -C "$WORK/dist" diff --cached --quiet; then
    echo "builder-dist already has this version."
    exit 0
fi
git -C "$WORK/dist" -c user.name="Claude" -c user.email="noreply@anthropic.com" \
    commit --quiet -m "$MESSAGE" -m "Built from ${COMMIT:0:7}."
git -C "$ROOT" fetch --quiet "$WORK/dist" "HEAD:refs/dist/$BRANCH"
git -C "$ROOT" push --quiet "$REMOTE" "+refs/dist/$BRANCH:refs/heads/$BRANCH"
git -C "$ROOT" update-ref -d "refs/dist/$BRANCH"
git -C "$ROOT" update-ref -d "refs/dist-base/$BRANCH" 2>/dev/null || true
echo "Pushed ${COMMIT:0:7} to $BRANCH: $MESSAGE"
