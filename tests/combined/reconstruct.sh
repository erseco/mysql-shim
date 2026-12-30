#!/bin/sh
# Check that the eight branches are one stack, and print what identifies the
# combined tree, which is the last branch.
#
#   sh tests/combined/reconstruct.sh [remote]     (the default is origin)
#
# "implementation" is the checksum that the Playgrounds record for the PHP
# files they copy: it does not change when a branch only adds tests or
# documents, so results can name it.
set -eu
REMOTE=${1:-origin}
BRANCHES="test/playground-sql-differences fix/varchar-narrowing feat/spatial-predicates
  test/unicode-comparison-benchmark feat/unicode-equality fix/fulltext-boolean-groups
  fix/decimal-upsert-insert-ids test/combined-playground-validation"

checksum() {
  git ls-tree -r --name-only "$1" -- autoload.php mysqli.php src translator | grep '\.php$' | LC_ALL=C sort |
    while read -r path; do
      printf '%s  ./%s\n' "$(git show "$1:$path" | shasum -a 256 | cut -d' ' -f1)" "$path"
    done | shasum -a 256 | cut -d' ' -f1
}

# shellcheck disable=SC2086
git fetch --quiet "$REMOTE" main $BRANCHES
previous=$REMOTE/main
echo "$(git rev-parse --short "$previous") main, implementation $(checksum "$previous")"
for branch in $BRANCHES; do
  git merge-base --is-ancestor "$previous" "$REMOTE/$branch" || {
    echo "reconstruct.sh: $branch does not contain $previous" >&2
    exit 1
  }
  echo "$(git rev-parse --short "$REMOTE/$branch") $branch, $(git rev-list --count "$previous..$REMOTE/$branch") commits, implementation $(checksum "$REMOTE/$branch")"
  previous=$REMOTE/$branch
done
echo "combined tree $(git rev-parse "$previous^{tree}")"
