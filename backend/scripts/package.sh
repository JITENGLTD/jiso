#!/bin/sh
# Build the delivery archive of the application.
#
#     sh scripts/package.sh [output.zip]
#
# The archive holds the application, the documentation and the tests. It does
# not hold the .env file of the server, the logs, the media that was uploaded
# or the scratch files of storage/ - those belong to the installation, not to
# the delivery.
set -eu

ROOT=$(cd "$(dirname "$0")/.." && pwd)
OUT=${1:-"$ROOT/jiso.zip"}

cd "$ROOT"

rm -f "$OUT"

# The list is built first, so the archive is the same on every run and the
# empty folders that the server needs are in it as well.
LIST=$(mktemp)
trap 'rm -f "$LIST"' EXIT

find . -type d \
    \( -path './.git' -o -path './.mavis' -o -path './.home' -o -path './.agents' \
       -o -path './.plugin-cache' -o -path './.skills' -o -path './.archon' \
       -o -path './mavis-deep-research' -o -path './attachments' \
       -o -path './storage/logs' -o -path './storage/tmp' -o -path './storage/cache' \
       -o -path './storage/business' -o -path './storage/uploads' -o -path './storage/media' \) \
    -prune -o -type f -print | sed 's|^\./||' | grep -v '^\.env$' \
    | grep -v '^jiso\.zip$' | grep -v '^jiso-.*\.zip$' \
    | grep -v '^nexachat.*\.zip$' \
    | grep -v '__pycache__' | grep -v '\.pyc$' \
    | grep -v '/\.git/' | grep -v '/\.idea/' | grep -v '/\.vscode/' \
    | grep -v '\.DS_Store$' | sort > "$LIST"

# The folders that the server writes into must exist after the extraction.
find . -type d \
    \( -path './.git' -o -path './.mavis' -o -path './.home' -o -path './.agents' \
       -o -path './.plugin-cache' -o -path './.skills' -o -path './.archon' \
       -o -path './mavis-deep-research' -o -path './attachments' \
       -o -path './storage/logs' -o -path './storage/tmp' -o -path './storage/cache' \
       -o -path './storage/business' -o -path './storage/uploads' -o -path './storage/media' \) \
    -prune -o -type d -print | sed 's|^\./||' | grep -v '^\.$' | grep -v '^\.env$' \
    | grep -v '/\.git/' | grep -v '/\.idea/' | grep -v '/\.vscode/' \
    | grep -v '__pycache__' | sort >> "$LIST"

# The folders the server writes into are empty in the archive, but they have
# to be there after the extraction.
for folder in storage/logs storage/tmp storage/cache storage/business \
             storage/uploads storage/media; do
    printf '%s/\n' "$folder" >> "$LIST"
done

if command -v zip >/dev/null 2>&1; then
    zip -q -X "$OUT" -@ < "$LIST"
else
    python3 - "$OUT" "$LIST" <<'PY'
import sys, zipfile
out, listing = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as archive:
    for line in open(listing, encoding="utf-8"):
        name = line.strip()
        if not name:
            continue
        if name.endswith("/"):
            archive.writestr(name, "")
        else:
            archive.write(name, name)
PY
fi

echo "Wrote $OUT ($(wc -l < "$LIST") entries)"
