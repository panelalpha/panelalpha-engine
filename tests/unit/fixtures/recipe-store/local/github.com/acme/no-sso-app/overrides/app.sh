#!/bin/bash
# No users:sso: the app has no way to sign someone in without their password.
case "$1" in
    info) echo '["users:list"]' ;;
    users:list) echo '[]' ;;
    *) echo '{"error":"unknown command"}' >&2; exit 1 ;;
esac
