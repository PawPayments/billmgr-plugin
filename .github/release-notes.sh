#!/bin/sh
# Release notes of a component (plugin or SDK), from its changelog: CHANGELOG.md ("## X.Y.Z" sections) or, for
# the WordPress plugin, its readme.txt ("= X.Y.Z =" sections). Each component ships a byte-identical copy as
# .github/release-notes.sh: its GitHub workflows take the release text from it, and ci/github-publish.sh
# refuses a release tag without notes (and a copy that differs from this file).
#
#   release-notes.sh X.Y.Z        the notes of that version (a leading "v" is dropped); fails when there are none
#   release-notes.sh --versions   every version the changelog has
set -eu
arg=${1:?usage: $0 X.Y.Z | --versions}
root=$(dirname "$0")/..
if [ -f "$root/CHANGELOG.md" ]; then
  file=$root/CHANGELOG.md heading='^## '
else
  file=$(ls "$root"/*/readme.txt 2>/dev/null | head -n 1) heading='^= '
fi
[ -n "$file" ] && [ -f "$file" ] || { echo "no CHANGELOG.md or */readme.txt in $root" >&2; exit 1; }
# The version is the second field of a heading ("## 2.1.2 - date", "= 2.1.2 ="); in readme.txt a
# "== Section ==" line also ends the notes.
if [ "$arg" = --versions ]; then
  awk -v h="$heading" '$0 ~ h && $2 ~ /^[0-9]/ { print $2 }' "$file"
  exit 0
fi
version=${arg#v}
notes=$(awk -v h="$heading" -v v="$version" '
  $0 ~ h || /^== / { if (found) exit; if ($0 ~ h && $2 == v) found = 1; next }
  found { print }
' "$file" | sed -e '/./,$!d')
[ -n "$(printf '%s' "$notes" | tr -d '[:space:]')" ] || { echo "$file has no notes for $version" >&2; exit 1; }
printf '%s\n' "$notes"
