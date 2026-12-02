#!/bin/bash
# Generates the MySQL passwords once, in ~/.panelalpha (survives redeploys;
# ~/project does not).
set -e
cd ~/project

STORE="${HOME}/.panelalpha/xxl-job"
mkdir -p "${STORE}"
chmod 700 "${HOME}/.panelalpha" "${STORE}"

if [ ! -f "${STORE}/db.env" ]; then
    DB_PASS=$(openssl rand -hex 16)
    (umask 077
     printf 'MYSQL_PASSWORD=%s\nMYSQL_ROOT_PASSWORD=%s\n' "${DB_PASS}" "$(openssl rand -hex 16)" > "${STORE}/db.env"
     printf 'SPRING_DATASOURCE_PASSWORD=%s\n' "${DB_PASS}" > "${STORE}/app.env")
fi
chmod 600 "${STORE}/db.env" "${STORE}/app.env"

# XXL-JOB takes a password of 4-20 characters (its login form's maxlength="20"
# cuts a longer one, and its own password change refuses it), and the engine
# generates 24. So the admin's password is generated here, once, 20 letters and
# digits: the MySQL init script sets it (db reads this file after the engine's
# app-credentials.env, so it wins there) and `credentials.written_by_app` has
# the engine take it as the stored login after the app starts.
if [ ! -f "${STORE}/login.env" ]; then
    PW=$(LC_ALL=C tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 20)
    (umask 077; printf 'XXL_JOB_ADMIN_PASSWORD=%s\n' "${PW}" > "${STORE}/login.env")
fi
chmod 600 "${STORE}/login.env"
