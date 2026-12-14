#!/usr/bin/env bash
# Builds Vmmon_<version>.zip (folder inside: vmmon) from ./vmmon. Version is read from vmmon/config.php.
# With Node.js it also creates vmmon/integrity.json (SHA-256 of all files) and, when the signing keys are in
# VMMON_SIGN_ED25519 / VMMON_SIGN_MLDSA, vmmon/integrity.sig. Both are removed again after the zip is built.
set -euo pipefail; cd "$(dirname "$0")"
V=$(grep -o "VMMON_VERSION','[0-9.]*" vmmon/config.php | grep -o "[0-9.]*$")
rm -f "Vmmon_$V.zip"
if command -v node >/dev/null 2>&1; then
  node tools/make-manifest.mjs
  if [ -n "${VMMON_SIGN_ED25519:-}" ] && [ -n "${VMMON_SIGN_MLDSA:-}" ]; then
    node tools/sign-manifest.mjs
  else
    echo "Manifest is NOT signed (signing keys missing)."
  fi
fi
zip -qr "Vmmon_$V.zip" vmmon -x '*.log' -x 'vmmon/update_tmp/*' -x 'vmmon/config.local.php' -x 'vmmon/backups/*.zip'
rm -f vmmon/integrity.json vmmon/integrity.sig
echo "Vmmon_$V.zip"
