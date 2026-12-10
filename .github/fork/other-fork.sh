#!/usr/bin/env bash
# Fails while another fork of OpnForm, mon5termatt/OpnForm (branch license-bypass), has a commit
# that is not in upstream's main and not listed in .github/fork/other-fork, and names each one, so
# someone looks at it and copies its fixes by hand. Run by .github/workflows/fork-sync.yml; needs
# UPSTREAM (owner/name).
set -euo pipefail

: "${UPSTREAM:?owner/name of the upstream repository}"
OTHER=mon5termatt/OpnForm
OTHER_BRANCH=license-bypass
LIST="$(cd "$(dirname "$0")" && pwd)/other-fork"

cd "$(mktemp -d)"
git init --quiet
# Commits only: what changed is read on GitHub.
git fetch --quiet --no-tags --filter=blob:none "https://github.com/$UPSTREAM.git" "+refs/heads/main:refs/upstream"
git fetch --quiet --no-tags --filter=blob:none "https://github.com/$OTHER.git" "+refs/heads/$OTHER_BRANCH:refs/other"

new="$(git log --no-merges --reverse --format='%H %s' refs/other ^refs/upstream |
  awk -F'\t' 'NR == FNR { if ($1 !~ /^#/ && $1 != "") seen[$1] = 1; next } !seen[substr($0, 1, 40)]' "$LIST" -)"

if [ -n "$new" ]; then
  while read -r sha subject; do
    echo "::error::New in $OTHER: https://github.com/$OTHER/commit/$sha $subject"
  done <<<"$new"
  echo "Look at each, copy what fixes a real bug as a branch of this fork, and list each in .github/fork/other-fork."
  exit 1
fi
echo "Nothing new in $OTHER."
