#!/bin/bash
#
# OpenLiteSpeed makes each cache storagePath nobody:nogroup every time it starts;
# the image's lswsctrl wrapper then runs panelalpha-lscache-owners, which gives
# each site's .lscache under /home the group of the directory it sits in (the
# account's) and leaves a planted link alone.
#
#   bash tests/scripts/openlitespeed-lscache-owners.test.sh

set -euo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
OWNERS="$ROOT/dockerfiles/openlitespeed/lscache-owners"
WRAPPER="$ROOT/dockerfiles/openlitespeed/lswsctrl"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

PASS=0
FAIL=0
check() {
    if [[ "$3" == "$2" ]]; then
        printf '  ok    %s\n' "$1"
        PASS=$((PASS + 1))
    else
        printf '  FAIL  %s\n        expected: %s\n        actual:   %s\n' "$1" "$2" "$3"
        FAIL=$((FAIL + 1))
    fi
}

# chown is recorded, not run: the test is not root.
mkdir -p "$W/bin"
printf '#!/bin/sh\necho "$*" >>"%s/chown.log"\n' "$W" >"$W/bin/chown"
chmod +x "$W/bin/chown"
: >"$W/chown.log"

home="$W/home"
mkdir -p "$home/shop/shop.test/.lscache" "$home/shop/blog.test/.lscache" "$home/evil/e.test" "$W/elsewhere" "$W/conf/vhosts"
ln -s "$W/elsewhere" "$home/evil/e.test/.lscache"
gid=$(stat -c %g "$home/shop/shop.test")
cat >"$W/conf/vhosts/shop.test.conf" <<CONF
module cache {
  storagePath $home/shop/shop.test/.lscache
  ls_enabled 1
}
CONF
cat >"$W/conf/vhosts/blog.test.conf" <<CONF
module cache {
  storagePath $home/shop/blog.test/.lscache
}
CONF
cat >"$W/conf/vhosts/e.test.conf" <<CONF
module cache {
  storagePath $home/evil/e.test/.lscache
}
CONF
cat >"$W/conf/httpd_config.conf" <<CONF
module cache {
  storagePath /usr/local/lsws/cachedata
}
CONF

PATH="$W/bin:$PATH" LSWS_CONF_DIR="$W/conf" LSCACHE_HOME="$home" sh "$OWNERS"
check "each site's cache gets nobody and the group of its site directory" \
    "$(printf -- '-h nobody:%s %s\n-h nobody:%s %s' "$gid" "$home/shop/blog.test/.lscache" "$gid" "$home/shop/shop.test/.lscache")" \
    "$(sort "$W/chown.log")"
check "a planted link is not followed, and a cache outside /home is not touched" 0 "$(grep -c 'evil\|cachedata' "$W/chown.log" || true)"

echo "the config copies:"
mkdir -p "$W/lsconf/vhosts/Example" "$W/lsadmin"
touch "$W/lsconf/httpd_config.conf" "$W/lsconf/httpd_config.conf0" "$W/lsconf/httpd_config.conf.txt" "$W/lsconf/mime.properties" \
    "$W/lsconf/mime.properties0" "$W/lsconf/vhosts/shop.test.conf" "$W/lsconf/vhosts/shop.test.conf0" "$W/lsconf/vhosts/shop.test.conf.txt" \
    "$W/lsconf/vhosts/Example/vhconf.conf0" "$W/lsadmin/admin_config.conf0" "$W/lsadmin/admin_config.conf"
LSWS_CONF_DIR="$W/lsconf" LSWS_ADMIN_CONF_DIR="$W/lsadmin" sh "$ROOT/dockerfiles/openlitespeed/config-backups"
check "every copy is removed" "$(printf '%s\n' "$W/lsadmin/admin_config.conf" "$W/lsconf/httpd_config.conf" "$W/lsconf/mime.properties" "$W/lsconf/vhosts/shop.test.conf")" \
    "$(find "$W/lsconf" "$W/lsadmin" -type f | sort)"

echo "the lswsctrl wrapper:"
check "runs the real lswsctrl with the same arguments" 1 "$(grep -c '^/usr/local/lsws/bin/lswsctrl.open "\$@"$' "$WRAPPER")"
check "acts after a start or restart" 1 "$(grep -c '^start | restart | condrestart | fullrestart | reload)$' "$WRAPPER")"
check "puts the owners back" 1 "$(grep -c '^    /usr/local/bin/panelalpha-lscache-owners || true$' "$WRAPPER")"
check "removes the copies now and over the next 20 s, detached" 1 "$(grep -c 'for wait in 2 3 5 10; do sleep "$wait" && /usr/local/bin/panelalpha-lsws-config-backups; done) </dev/null >/dev/null 2>&1 &' "$WRAPPER")"
check "keeps lswsctrl's exit status" 1 "$(grep -c '^exit "\$status"$' "$WRAPPER")"
check "the image installs it as lswsctrl" 1 "$(grep -c 'ln -sfn lswsctrl.panelalpha /usr/local/lsws/bin/lswsctrl' "$ROOT/dockerfiles/Dockerfile-openlitespeed")"

echo
echo "${PASS} passed, ${FAIL} failed"
[ "$FAIL" -eq 0 ]
