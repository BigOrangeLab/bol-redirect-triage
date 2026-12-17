#!/usr/bin/env bash
#
# Run the Playground demo locally, from this checkout.
#
# Works while the repository is private: instead of fetching the plugin from
# GitHub, it zips this working copy (uncommitted edits included) and points
# the demo blueprint at that zip. Needs Node.js (for npx).
#
#   .wordpress-org/blueprints/local-demo.sh          # http://127.0.0.1:9400
#   PORT=9500 .wordpress-org/blueprints/local-demo.sh
#
# Stop it with Ctrl-C; the temporary bundle is removed on exit.

set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
root="$(cd "$here/../.." && pwd)"
bundle="$(mktemp -d)"
trap 'rm -rf "$bundle"' EXIT

# Tracked files as they are now, including uncommitted changes.
rev="$(git -C "$root" stash create)"
git -C "$root" archive --format=zip --prefix=bol-redirect-triage/ \
	-o "$bundle/bol-redirect-triage.zip" "${rev:-HEAD}"

# The demo blueprint, with the plugin taken from the bundle instead of GitHub.
node -e '
	const fs = require("fs");
	const bp = JSON.parse(fs.readFileSync(process.argv[1], "utf8"));
	const step = bp.steps.find(s => s.step === "installPlugin" && s.pluginData && s.pluginData.resource === "git:directory");
	if (!step) { console.error("No git:directory plugin step found in the blueprint."); process.exit(1); }
	step.pluginData = { resource: "bundled", path: "/bol-redirect-triage.zip" };
	fs.writeFileSync(process.argv[2], JSON.stringify(bp, null, "\t"));
' "$here/blueprint.json" "$bundle/blueprint.json"

echo "Starting the Redirect Triage demo on http://127.0.0.1:${PORT:-9400} (Ctrl-C to stop)…"
npx -y @wp-playground/cli@latest server \
	--blueprint="$bundle" \
	--blueprint-may-read-adjacent-files \
	--port="${PORT:-9400}"
