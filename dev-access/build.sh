#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
mkdir -p build
rm -f build/fc-dev-access.zip
zip -rq build/fc-dev-access.zip fc-dev-access
echo "build/fc-dev-access.zip"
