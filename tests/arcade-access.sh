#!/usr/bin/env bash
# Run as an unprivileged user. No shared database, web server or account is used.
set -euo pipefail
cd "$(dirname "$0")/.."
bin=$(pg_config --bindir)
sandbox=$(mktemp -d /tmp/wowie-arcade-XXXXXXXX)
cleanup() {
    for service in nginx fpm; do
        if [[ -s "$sandbox/$service.pid" ]]; then
            kill "$(cat "$sandbox/$service.pid")" || true
        fi
    done
    if [[ -s "$sandbox/pg/postmaster.pid" ]]; then
        "$bin/pg_ctl" -D "$sandbox/pg" -m fast -w stop
    fi
    rm -rf -- "$sandbox"
}
trap cleanup EXIT

"$bin/initdb" --auth-local=trust --auth-host=reject -D "$sandbox/pg" >/dev/null
"$bin/pg_ctl" -D "$sandbox/pg" -o "-k $sandbox -c listen_addresses=''" -l "$sandbox/pg.log" -w start
psql -X -h "$sandbox" -U "$(id -un)" -d postgres -v ON_ERROR_STOP=1 \
    -f docs/postgres/updates/001_initial_schema.sql >"$sandbox/init.log"

port=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1])')
origin="https://127.0.0.1:$port"
openssl req -new -newkey rsa:2048 -nodes -x509 -days 1 -subj /CN=localhost \
    -keyout "$sandbox/key" -out "$sandbox/cert" 2>/dev/null
cat > "$sandbox/test.env" <<EOF
WOWIE_DB_DSN="pgsql:host=$sandbox;dbname=postgres"
WOWIE_DB_USER=$(id -un)
WOWIE_DB_PASSWORD=unused
WOWIE_JWT_SECRET=$(openssl rand -hex 32)
WOWIE_CORS_ORIGINS=$origin
WOWIE_REGISTRATION_ENABLED=true
EOF
cat > "$sandbox/php.conf" <<EOF
[global]
pid=$sandbox/fpm.pid
error_log=$sandbox/fpm.log
[www]
listen=$sandbox/fpm.sock
pm=static
pm.max_children=4
env[WOWIE_ENV_FILE]=$sandbox/test.env
php_admin_flag[display_errors]=off
php_admin_flag[log_errors]=on
php_admin_value[error_log]=$sandbox/php-errors.log
EOF
php-fpm8.5 -y "$sandbox/php.conf" -D

# Exercise the checked-in HTTPS server, substituting only local listeners,
# certificates, log files, document roots and the private FastCGI socket.
ln -s /etc/nginx/{fastcgi_params,fastcgi.conf,snippets} "$sandbox/"
cat > "$sandbox/nginx.conf" <<EOF
pid $sandbox/nginx.pid;
error_log $sandbox/error.log;
events {}
http {
include /etc/nginx/mime.types;
client_body_temp_path $sandbox/body;
fastcgi_temp_path $sandbox/fastcgi;
proxy_temp_path $sandbox/proxy;
uwsgi_temp_path $sandbox/uwsgi;
scgi_temp_path $sandbox/scgi;
EOF
sed -e '/listen 80/,$d' -e '/listen \[::\]/d' -e "s/listen 443 ssl/listen 127.0.0.1:$port ssl/" \
    -e "s|ssl_certificate .*;|ssl_certificate $sandbox/cert;|" \
    -e "s|ssl_certificate_key .*;|ssl_certificate_key $sandbox/key;|" -e '/letsencrypt/d' \
    -e "s|/var/www/wowiekowie.com|$PWD|g;s|/var/log/nginx|$sandbox|g;s|/run/php/php8.5-fpm.sock|$sandbox/fpm.sock|g" \
    deploy/nginx/wowiekowie.com.conf | sed '$d' >> "$sandbox/nginx.conf"
echo '}' >> "$sandbox/nginx.conf"
nginx -t -p "$sandbox/" -c "$sandbox/nginx.conf"
nginx -p "$sandbox/" -c "$sandbox/nginx.conf"
node tests/arcade-access.browser.mjs "$origin"

# A valid browser cookie must stop working when its backing row changes.
curl --silent --show-error --fail --insecure --noproxy '*' -o /dev/null -c "$sandbox/cookies" \
    -H "Origin: $origin" -H 'X-Wowie-Auth-Mode: cookie' -H 'Content-Type: application/json' \
    --data '{"email":"expiry@example.test","display_name":"Expiry","password":"temporary-test-only"}' \
    "$origin/api/v1/auth/register"
module_status() {
    curl --silent --show-error --insecure --noproxy '*' -o /dev/null -w '%{http_code}' \
        -b "$sandbox/cookies" "$origin/games/arcade/ui.mjs"
}
update_fixture() {
    psql -X -h "$sandbox" -U "$(id -un)" -d postgres -v ON_ERROR_STOP=1 -c "$1" >/dev/null
}
[[ $(module_status) == 200 ]]
update_fixture "UPDATE users SET status='disabled' WHERE email='expiry@example.test'"
[[ $(module_status) == 403 ]]
update_fixture "UPDATE users SET status='active' WHERE email='expiry@example.test'"
[[ $(module_status) == 200 ]]
update_fixture "UPDATE refresh_tokens SET expires_at=now() WHERE user_id=(SELECT id FROM users WHERE email='expiry@example.test')"
[[ $(module_status) == 403 ]]
echo 'Disabled accounts and expired sessions denied.'
