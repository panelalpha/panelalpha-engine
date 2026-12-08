#!/bin/bash
case "$1" in
    info) echo '["users:list","users:sso"]' ;;
    users:list) echo '[]' ;;
    users:sso) echo '{"url":"https://app.example.test/login?token=t"}' ;;
    *) echo '{"error":"unknown command"}' >&2; exit 1 ;;
esac
