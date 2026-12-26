#!/usr/bin/env bash
# Run this plugin's Pest suite against a VCTRbase checkout: $CORE, by default the sibling
# ../../vctrbase-php at whatever commit it is on. Arguments go to pest.
#   bash scripts/test-in-app.sh
#   CORE=~/worktrees/my-branch bash scripts/test-in-app.sh --filter=Webhook
set -euo pipefail
PLUGIN="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
exec sh "${CORE:-$PLUGIN/../../vctrbase-php}/scripts/test-plugins.sh" "$PLUGIN" -- "$@"
