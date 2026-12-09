#!/bin/bash
# Runs the confirmation v2 regression against a Moodle site (DEV-type sites only, never production).
#   tests/regression/run-confirmation-v2.sh <moodle dirroot> <site url> [web server user]
# Installs the throw-away tool plugin local_aicv2qa (tests/fixtures/aicv2qa), runs
# confirmation-v2-regression.php, then uninstalls and removes the fixture again.
set -u
ROOT=${1:?moodle dirroot}; BASE=${2:?site url}; WWW=${3:-www-data}
HERE=$(cd "$(dirname "$0")" && pwd); FIX="$HERE/../fixtures/aicv2qa"; DEST="$ROOT/local/aicv2qa"
if [ -e "$DEST" ]; then echo "refusing: $DEST exists" >&2; exit 2; fi
mkdir -p "$DEST/classes/module" "$DEST/lang/en"
cp "$FIX/version.php.txt" "$DEST/version.php"; cp "$FIX/lib.php.txt" "$DEST/lib.php"
cp "$FIX/lang.php.txt" "$DEST/lang/en/local_aicv2qa.php"; cp "$FIX/qa_module.php.txt" "$DEST/classes/module/qa_module.php"
chmod -R a+rX "$DEST"
sudo -u "$WWW" php "$ROOT/admin/cli/upgrade.php" --non-interactive >/dev/null || { echo "fixture install failed" >&2; rm -rf "$DEST"; exit 2; }
sudo -u "$WWW" php "$HERE/confirmation-v2-regression.php" --root="$ROOT" --base="$BASE"; RC=$?
sudo -u "$WWW" php "$ROOT/admin/cli/uninstall_plugins.php" --plugins=local_aicv2qa --run >/dev/null
rm -rf "$DEST"
sudo -u "$WWW" php "$ROOT/admin/cli/purge_caches.php"
exit $RC
