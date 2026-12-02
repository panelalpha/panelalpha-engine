#!/bin/sh
# Runs inside the app container in the install and upgrade stages, before
# Apache binds, so Flarum's web installer is never open to a visitor.
# Idempotent: every boot replays it.
#   1. config.php (written once by the installer) lives in /pa, which is
#      ~/.panelalpha/flarum and outlives the checkout a redeploy empties; it is
#      copied back into /app before anything reads it.
#   2. With no config.php and an empty database, Flarum is installed with
#      `php flarum install` and the login the engine generated
#      (~/.panelalpha/app-credentials.env), and config.php is kept in /pa.
set -eu
cd /app
say() { echo "[flarum] $*" >&2; }

# Flarum writes caches, sessions and logs here and refuses to boot without them.
mkdir -p /app/storage/cache /app/storage/formatter /app/storage/less /app/storage/locale \
    /app/storage/logs /app/storage/sessions /app/storage/tmp /app/storage/views /app/public/assets

if [ ! -f /app/config.php ] && [ -s /pa/config.php ]; then
    cp /pa/config.php /app/config.php
    say "config.php restored from ~/.panelalpha/flarum"
fi
if [ -f /app/config.php ]; then
    exit 0
fi

: "${FLARUM_ADMIN_USERNAME:?missing}" "${FLARUM_ADMIN_EMAIL:?missing}" "${FLARUM_ADMIN_PASSWORD:?missing}"

# Wait for the database, then refuse to install over one that already has
# Flarum's tables (a site whose config.php was lost): the installer would fail
# on them, and the forum's data is not ours to drop.
tables=$(php -r '
    for ($i = 0; $i < 60; $i++) {
        try {
            $pdo = new PDO(sprintf("mysql:host=%s;port=%s;dbname=%s", getenv("DB_HOST") ?: "127.0.0.1", getenv("DB_PORT") ?: "3306", getenv("DB_DATABASE")), getenv("DB_USERNAME"), getenv("DB_PASSWORD"));
            echo count($pdo->query("SHOW TABLES")->fetchAll());
            exit(0);
        } catch (Throwable $e) {
            sleep(2);
        }
    }
    fwrite(STDERR, "database unreachable: " . $e->getMessage() . "\n");
    exit(1);
')
if [ "$tables" != 0 ]; then
    say "WARNING: no config.php but the database already has $tables tables; not installing over them"
    exit 0
fi

# The install file holds the passwords, so it is written by PHP from the
# environment (never on a command line) into a private temporary file.
umask 077
file=$(mktemp /tmp/flarum-install.XXXXXX)
trap 'rm -f "$file"' EXIT
php -r '
    echo json_encode([
        "debug" => false,
        "baseUrl" => rtrim(getenv("APP_URL") ?: "http://localhost", "/"),
        "databaseConfiguration" => [
            "driver" => "mysql",
            "host" => getenv("DB_HOST") ?: "127.0.0.1",
            "port" => (int) (getenv("DB_PORT") ?: 3306),
            "database" => getenv("DB_DATABASE"),
            "username" => getenv("DB_USERNAME"),
            "password" => getenv("DB_PASSWORD"),
            "prefix" => "",
        ],
        "adminUser" => [
            "username" => getenv("FLARUM_ADMIN_USERNAME"),
            "password" => getenv("FLARUM_ADMIN_PASSWORD"),
            "email" => getenv("FLARUM_ADMIN_EMAIL"),
        ],
        "settings" => ["forum_title" => "Flarum"],
    ]);
' > "$file"
umask 022

say "installing Flarum"
php flarum install --file="$file"
cp /app/config.php /pa/config.php
chmod 600 /pa/config.php
say "installed; config.php kept in ~/.panelalpha/flarum"
