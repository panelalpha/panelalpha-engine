#!/bin/sh
# Runs in the app container on the start stage, before the entrypoint execs
# Apache. /app is ~/project (wiped on every deploy); /pa-adminer is
# ~/.panelalpha/adminer, which survives.
#
# Its one job: put the database login the engine provisioned for this project
# where the deploy can read it back after the app started
# (panelalpha.yaml: credentials.written_by_app). Adminer has no account of its
# own -- the login a visitor signs in with is the MySQL user the engine created
# -- so the engine cannot generate it and the app has to hand it over.
#
# Rewritten on every boot, because the DB_* in this container's environment are
# what the engine will provision on the next deploy too: the file is a copy of
# them, not a second source of truth.
set -eu

: "${DB_DATABASE:?missing}" "${DB_USERNAME:?missing}" "${DB_PASSWORD:?missing}"

DIR=/pa-adminer
if [ ! -d "$DIR" ]; then
	echo "panelalpha/adminer: $DIR is not mounted; the compose override did not apply" >&2
	exit 1
fi

# 0600 through umask rather than chmod: nothing else in the account needs it.
umask 077
TMP="$DIR/login.env.new"
{
	echo '# Written on every boot from the DB_* variables the engine provisioned for this project.'
	printf "ADMINER_USERNAME='%s'\n" "$DB_USERNAME"
	printf "ADMINER_PASSWORD='%s'\n" "$DB_PASSWORD"
} > "$TMP"
mv -f "$TMP" "$DIR/login.env"

echo "panelalpha/adminer: the login for database ${DB_DATABASE} is in ~/.panelalpha/adminer/login.env" >&2
