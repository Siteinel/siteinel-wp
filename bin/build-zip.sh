#!/bin/bash
# Build the installable plugin from the last commit: bin/build-zip.sh [output.zip]
# Prints the version. Fails when the plugin header, the readme and SITEINEL_VERSION disagree.
set -euo pipefail
cd "$(dirname "$0")/.."
out=${1:-siteinel.zip}
version=$(sed -n 's/^ \* Version: *//p' siteinel.php)
stable=$(sed -n 's/^Stable tag: *//p' README.txt)
constant=$(sed -n "s/.*define( *'SITEINEL_VERSION', *'\([^']*\)'.*/\1/p" siteinel.php)
if [ -z "$version" ] || [ "$version" != "$stable" ] || [ "$version" != "$constant" ]; then
  echo "Versions differ: header '$version', readme '$stable', constant '$constant'" >&2
  exit 1
fi
git archive --format=zip --prefix=siteinel/ -o "$out" HEAD
echo "$version"
