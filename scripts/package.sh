#!/usr/bin/env bash
set -euo pipefail
rm -rf dist-package
mkdir -p dist-package/api
cp -R dist/. dist-package/
cp -R public/api/. dist-package/api/
rm -f dist-package/branding/README.md
