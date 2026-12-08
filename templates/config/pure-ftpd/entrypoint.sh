#! /bin/sh
#
# entrypoint.sh

set -e

[[ "$DEBUG" == "true" ]] && set -x

[[ -f /etc/pureftpd/pureftpd.passwd ]] && /usr/bin/pure-pw mkdb

# Explicit FTPS (AUTH TLS) with the engine's own certificate, crt/server.cert and crt/server.key: the self-signed one
# the installer made, or the Let's Encrypt one that replaced it. -Y 1 offers TLS and still accepts plain FTP.
# pure-ftpd loads the pair once, at its start, and exits when it cannot: a pair it refuses would take plain FTP down
# with it and restart the container for ever. So it is tried first, on a loopback port of this container, and FTP
# starts without TLS when that copy does not keep running. The command line appends $PURE_FTPD_TLS.
CERT_DIR=${PURE_FTPD_CERT_DIR:-/etc/ssl/panelalpha}
PURE_FTPD=${PURE_FTPD_BIN:-/usr/sbin/pure-ftpd}
PURE_FTPD_TLS=""
tls_args="-Y 1 -2 $CERT_DIR/server.cert,$CERT_DIR/server.key"
if [ -s "$CERT_DIR/server.cert" ] && [ -s "$CERT_DIR/server.key" ]; then
    # shellcheck disable=SC2086
    "$PURE_FTPD" -S 127.0.0.1,${PURE_FTPD_TLS_PROBE_PORT:-2121} -E $tls_args </dev/null >/dev/null 2>&1 &
    probe=$!
    sleep "${PURE_FTPD_TLS_PROBE_SECONDS:-1}"
    if kill -0 "$probe" 2>/dev/null; then
        kill "$probe" 2>/dev/null || true
        wait "$probe" 2>/dev/null || true
        PURE_FTPD_TLS=$tls_args
        echo "FTP: explicit TLS (AUTH TLS) with $CERT_DIR/server.cert; plain FTP is accepted too"
    else
        wait "$probe" 2>/dev/null || true
        echo "FTP: pure-ftpd refused $CERT_DIR/server.cert with its key; serving plain FTP only" >&2
    fi
else
    echo "FTP: no engine certificate in $CERT_DIR; serving plain FTP only" >&2
fi
export PURE_FTPD_TLS

exec "$@"
