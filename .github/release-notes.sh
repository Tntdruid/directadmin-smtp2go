#!/bin/sh
# Prints GitHub release notes for a version: its CHANGELOG.md section plus
# install/update instructions.
#
#   sh .github/release-notes.sh 1.0 > notes.md
set -eu

version=$1
repo=https://github.com/Tntdruid/directadmin-smtp2go

changes=$(awk -v v="$version" '
    /^## / { if (found) exit; if ($2 == v) { found = 1; next } }
    found { print }
' CHANGELOG.md | sed -e '/./,$!d')

if [ -z "$changes" ]; then
    echo "No CHANGELOG.md section for $version" >&2
    exit 1
fi

cat <<NOTES
## What's new

$changes

## Install or update

- **Existing installs:** DirectAdmin → Plugin Manager → **Update**, then as
  root run \`scripts/smtp2go smarthost\` in the plugin directory if the
  changelog mentions the Exim configuration.
- **New installs:** follow the [install guide]($repo#install).

**Full changelog:** [CHANGELOG.md]($repo/blob/v$version/CHANGELOG.md)
NOTES
