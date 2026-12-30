#!/bin/sh
# The inventory as it was made, in one place: the plugin list as downloaded, the proxy
# ranking, the hand-chosen groups, and the archives.
#
# Usage: inventory.sh <private-dir for pluglist.json and stars.json> <artifact-dir>
set -eu
HERE=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
RAW=${1:?} ; ARTIFACTS=${2:?}
mkdir -p "$RAW" "$ARTIFACTS"
[ -f "$RAW/pluglist.json" ] || curl -sS -L -f -m 120 -A "plugin-inventory/1.0 (compatibility test; curl)" \
  -o "$RAW/pluglist.json" https://download.moodle.org/api/1.3/pluglist.php
node "$HERE/inventory.mjs" stars "$RAW/pluglist.json" "$RAW/stars.json"
node "$HERE/inventory.mjs" select "$RAW/pluglist.json" "$RAW/stars.json" "$HERE/plugins.json" \
  --manual mod_checklist,block_completion_progress,mod_surveypro,mod_moodleoverflow,qtype_formulas,mod_coursecertificate \
  --requires tool_certificate,qbehaviour_adaptive_adapted_for_coderunner,qbehaviour_adaptivemultipart,qbehaviour_dfexplicitvaildate,qbehaviour_dfcbmexplicitvaildate,qbank_importasversion,qbehaviour_deferred_for_aitext,qbehaviour_immediate_for_aitext \
  --upgrade mod_customcert:2026100500
node "$HERE/inventory.mjs" fetch "$HERE/plugins.json" "$ARTIFACTS"
