#!/usr/bin/env bash
# Sync the working tree to a test engine host.
#
#   scripts/tools/sync-engine.sh root@<host> [--check]
#
# On a host that runs core from its tree (CORE_CODE=source in .env, as
# bootstrap-from-source.sh sets), `core` is bind-mounted into the container, so
# php-fpm serves changed PHP on the next request; queue workers need
# `php artisan queue:restart`. A host the installer set up runs the code built
# into core's image, which a sync does not change.
#
# Excluded: vendor/ and node_modules/ (installed by the image), core/storage/
# (a docker volume shadows it), .git/, and per-host runtime state (logs/,
# users/, webserver-config/, crt/, data/, pureftpd/, ssh host keys) that holds
# secrets which must not be copied between hosts.
set -euo pipefail

REMOTE="${1:?usage: sync-engine.sh root@HOST [--check]}"
CHECK="${2:-}"
ENGINE_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
DEST='/opt/panelalpha/shared-hosting'

EXCLUDES=(
  --exclude='.git/'
  --exclude='vendor/'
  --exclude='node_modules/'
  --exclude='core/storage/'
  --exclude='logs/'
  --exclude='users/'
  --exclude='webserver-config/'
  --exclude='crt/'
  --exclude='data/'
  --exclude='pureftpd/'
  --exclude='config/sftp/ssh_host_*'
  --exclude='*.log'
  --exclude='.aider*'
  --exclude='.env'
  --exclude='.env-core'
)

# --check reports what differs without writing.
if [[ "$CHECK" == '--check' ]]; then
  echo "=== differences on $REMOTE (no changes written) ==="
  rsync -rlptn --itemize-changes "${EXCLUDES[@]}" "$ENGINE_DIR/" "$REMOTE:$DEST/" \
    | grep -vE '^\.d|^$' | head -60
  echo "=== end (empty means identical) ==="
  exit 0
fi

echo "=== syncing $ENGINE_DIR -> $REMOTE:$DEST ==="
rsync -rlpt --info=stats2 "${EXCLUDES[@]}" "$ENGINE_DIR/" "$REMOTE:$DEST/"

# Verified by checksum because rsync can fail silently.
echo
echo "=== checksums (local vs remote) ==="
STATUS=0
for f in \
  core/app/Lib/Task/TaskReconciler.php \
  core/app/Console/Commands/Task/ReconcileTasksCommand.php \
  core/app/Console/Kernel.php \
  core/app/Lib/Deploy/Platform/Runtime/JsPackageManager.php \
  core/app/Lib/Deploy/DeployLog/FailureOutput.php \
  core/app/Lib/Deploy/Platform/Runtime/Php/PhpHostBuild.php \
  core/app/Http/Controllers/UserController.php \
  scripts/tools/app-support-batch.py \
  config/core/images.yaml
do
  L=$(md5sum "$ENGINE_DIR/$f" 2>/dev/null | cut -d' ' -f1)
  R=$(ssh -o ConnectTimeout=15 "$REMOTE" "md5sum $DEST/$f 2>/dev/null | cut -d' ' -f1")
  if [[ "$L" == "$R" && -n "$L" ]]; then
    echo "  OK    $f"
  else
    echo "  DIFF  $f  local=${L:-none} remote=${R:-none}"
    STATUS=1
  fi
done

exit $STATUS
