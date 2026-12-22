#!/bin/bash
#
# Copies the mail waiting for delivery out of a mail container from before its queue was kept on the host, so the
# recreate that mounts data/exim-spool does not lose it. The container is stopped first: a message delivered after the
# copy would be sent twice. Run right before `docker compose up`; does nothing once the queue is mounted.
#
#   bash scripts/keep-mail-queue.sh /opt/panelalpha/shared-hosting

set -euo pipefail

dir="${1:?usage: keep-mail-queue.sh <engine dir>}"
spool="$dir/data/exim-spool"

mkdir -p "$spool"

id=$(docker ps -aq --filter "label=com.docker.compose.project=shared-hosting" \
    --filter "label=com.docker.compose.service=mail" --filter "label=com.docker.compose.oneoff=False" | head -n1)
[ -n "$id" ] || exit 0
if docker inspect -f '{{range .Mounts}}{{println .Destination}}{{end}}' "$id" | grep -qx /var/spool/exim4; then
    exit 0
fi

# What an interrupted run copied may have been delivered since.
find "$spool" -mindepth 1 -delete
docker stop "$id" >/dev/null
if ! docker cp -a "$id:/var/spool/exim4/." "$spool/" >/dev/null; then
    docker start "$id" >/dev/null || true
    echo "The mail queue could not be copied to $spool" >&2
    exit 1
fi
echo "Kept the mail queue: $(find "$spool/input" -name '*-H' 2>/dev/null | wc -l) waiting message(s)"
