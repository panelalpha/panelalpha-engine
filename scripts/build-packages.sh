#!/bin/bash
set -e

cd "$(dirname "$0")"

docker_installed() {
    command -v docker >/dev/null 2>&1
}

if ! docker_installed; then
  echo "Could not detect docker, exiting"
  exit 1
fi

engine_dir="$(cd ".." && pwd)"
core_dir="$engine_dir/core"
force_core_build=false
DEBUG_MODE=0
while [[ $# -gt 0 ]]; do
    case "$1" in
    --debug)
        DEBUG_MODE=1
        shift
        ;;
    --force-core-build)
        force_core_build=true
        shift
        ;;
    --force)
        force_core_build=true
        shift
        ;;
    *)
        shift
        ;;
    esac
done

if [ "$DEBUG_MODE" = 1 ]; then
    set -x
fi

# build core package
if [[ "$force_core_build" = false ]] && [[ -d "$core_dir/vendor" ]]; then
  echo "API package already built, use '--force-core-build' to rebuild"
else
  if [[ -d "$core_dir/vendor" ]]; then
    rm -rf "$core_dir/vendor.bak"
    mv "$core_dir/vendor" "$core_dir/vendor.bak"
  fi
  # composer runs in the engine's core image, as installer.sh runs it
  core_image=$(sed -n '/^  core:$/,/^  [a-z]/s/^ *image: *//p' "$engine_dir/docker-compose.yml" | head -n1)
  docker image inspect "$core_image" >/dev/null 2>&1 || docker pull "$core_image"
  eval "$(grep '^COMPOSER_BIN_IMAGE=' "$engine_dir/scripts/installer.sh")"
  source <(sed -n '/^composer_in_core_image() {/,/^}$/p' "$engine_dir/scripts/installer.sh")
  composer_in_core_image "$core_image" "$core_dir" install
  echo "API package built"
fi
