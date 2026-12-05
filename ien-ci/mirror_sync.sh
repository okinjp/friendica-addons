#!/bin/sh
# ien mirror sync (GitHub Actions version) — keep in sync with the copy
# in the other fork repository; change both together.
#
# Fast-forward this repository's mirror branches (stable, develop) to
# upstream. Mirrors never carry fork changes: a mirror is only ever
# pushed when it is strictly behind upstream (fast-forward), never
# forced. A diverged mirror is reported and left alone.
#
# Push uses the fine-grained PAT in PUSH_TOKEN (the IEN_PUSH_TOKEN
# Actions secret) so the push triggers the normal verification
# workflows, exactly as the GitLab PAT push did. DRY_RUN=1 reports
# what would be pushed and pushes nothing (no token required).
set -eu

REPO="${REPO:-${GITHUB_REPOSITORY##*/}}"
case "$REPO" in
  friendica|friendica-addons) ;;
  *) echo "ERROR: REPO must be friendica or friendica-addons (got: $REPO)" >&2; exit 2 ;;
esac

if [ "${DRY_RUN:-0}" != "1" ] && [ -z "${PUSH_TOKEN:-}" ]; then
  echo "ERROR: mirror sync requires PUSH_TOKEN (or DRY_RUN=1)." >&2
  exit 2
fi

MIRROR_BRANCHES="${MIRROR_BRANCHES:-stable develop}"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

STATUS=0
dir="$WORK/$REPO"
if [ -n "${PUSH_TOKEN:-}" ]; then
  CLONE_URL="https://x-access-token:${PUSH_TOKEN}@github.com/okinjp/$REPO.git"
else
  CLONE_URL="https://github.com/okinjp/$REPO.git"
fi
git clone --quiet --no-checkout "$CLONE_URL" "$dir"
cd "$dir"
git remote add upstream "https://github.com/friendica/$REPO.git"
git fetch --quiet upstream
git fetch --quiet origin
for branch in $MIRROR_BRANCHES; do
  if ! git rev-parse --verify --quiet "upstream/$branch" >/dev/null; then
    echo "== $REPO/$branch: not present upstream, skipping"
    continue
  fi
  up="$(git rev-parse "upstream/$branch")"
  if ! git rev-parse --verify --quiet "origin/$branch" >/dev/null; then
    if [ "${DRY_RUN:-0}" = "1" ]; then
      echo "== $REPO/$branch: would create at upstream $up (dry run)"
    else
      git push --quiet origin "upstream/$branch:refs/heads/$branch"
      echo "== $REPO/$branch: created at upstream $up"
    fi
    continue
  fi
  cur="$(git rev-parse "origin/$branch")"
  if [ "$cur" = "$up" ]; then
    echo "== $REPO/$branch: up to date"
  elif git merge-base --is-ancestor "origin/$branch" "upstream/$branch"; then
    if [ "${DRY_RUN:-0}" = "1" ]; then
      echo "== $REPO/$branch: would fast-forward $cur -> $up (dry run)"
    else
      git push --quiet origin "upstream/$branch:refs/heads/$branch"
      echo "== $REPO/$branch: fast-forwarded $cur -> $up"
    fi
  else
    echo "== $REPO/$branch: DIVERGED from upstream (fork $cur, upstream $up), not touching"
    STATUS=1
  fi
done
exit "$STATUS"
