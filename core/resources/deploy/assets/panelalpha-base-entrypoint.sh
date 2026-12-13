#!/bin/sh
# Baked into the shared PHP base image. Everything per-project arrives on the
# bind mount; this only makes the container fit to receive it.
#
# No privilege dropping here: the compose file runs the container as the
# account (`user: "<uid>:<gid>"`), so Docker creates its stdio owned by that
# uid and Apache can open `ErrorLog /dev/stderr`. A process that starts as root
# and drops keeps root-owned stdio, and Apache fails with AH00091.
set -e

# --- stay transparent to an explicit command --------------------------------
#
# `docker run <image> composer install` and `docker run <image> php -m` have to
# keep working: the host build step is exactly that, and so is every operator
# looking at why an account is broken. Only a container started with the
# image's own default command gets the staged entrypoint.
if [ "$#" -gt 0 ] && [ "$1" != "apache2-foreground" ]; then
    exec docker-php-entrypoint "$@"
fi

# --- a vendor tree that went missing ----------------------------------------
#
# vendor/ lives in the customer's directory, so a restored backup or an SFTP
# clean-up can remove it. The deploy resolves vendor/ on the host; this covers
# a container that starts later and finds it gone. Best-effort: a boot must not
# fail because packagist is unreachable.
#
# composer.json's `config.vendor-dir` can move it (ownCloud uses lib/composer),
# so the path is read from there rather than assumed.
if [ -f /app/composer.json ]; then
    pa_vendor=$(sed -n 's/.*"vendor-dir"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' /app/composer.json | head -n 1)
    [ -n "$pa_vendor" ] || pa_vendor=vendor
    case "$pa_vendor" in
        /* | *..*) pa_vendor=vendor ;;
    esac

    if [ ! -f "/app/$pa_vendor/autoload.php" ]; then
        echo "panelalpha: $pa_vendor/ is missing; restoring it before serving" >&2
        ( cd /app && composer install --no-dev --no-interaction --no-scripts --no-plugins ) >&2 \
            || echo "panelalpha: could not restore $pa_vendor/; the application may not start" >&2
    fi
fi

# --- hand over to the project -----------------------------------------------
if [ -f /app/panelalpha-entrypoint.sh ]; then
    exec docker-php-entrypoint /bin/sh /app/panelalpha-entrypoint.sh
fi

# No staged entrypoint on the mount. Serve the tree rather than exiting: an
# account whose deploy half-finished is better off answering than crash-looping
# with nothing in the log.
echo "panelalpha: no /app/panelalpha-entrypoint.sh on the mount; serving directly" >&2
exec docker-php-entrypoint panelalpha-serve
