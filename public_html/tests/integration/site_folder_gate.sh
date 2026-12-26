#!/usr/bin/env bash
# @joinery-test
# name: site_folder
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 120
#
# Beside public_html and static_files, nothing in a site's folder is served,
# whichever website of the machine is asked (host_housekeeping.sh section 1d).
#
# A real Apache on ports of its own: the site's vhost, rendered from the shipped
# template, beside a default site over the folder above it, as Ubuntu's
# 000-default is. Asked by a name no site has, it answers for that default site.
# The control runs the same requests without the file housekeeping writes.
# Nothing of this machine's Apache is read or changed.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
TOOLS="$ROOT/maintenance_scripts/install_tools"
T=$(mktemp -d)
stop() { [ -s "$T/pid" ] && kill "$(cat "$T/pid")" 2>/dev/null; for _ in $(seq 50); do [ -e "$T/pid" ] || break; sleep 0.1; done; }
trap 'stop; rm -rf "${T:?}"' EXIT
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed+1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1)); fi
}
finish() { echo "site_folder gate: $passed passed, $failed failed"; [ "$failed" = 0 ]; exit; }

W="$T/var/www/html"
for s in st st_test; do mkdir -p "$W/$s"/{public_html,static_files,config,logs,backups,uploads,public_html_failed_1}; echo secret | tee "$W/$s/config/key" "$W/$s/logs/error.log" "$W/$s/backups/db.sql.gz" "$W/$s/uploads/private.pdf" "$W/$s/public_html_failed_1/old.txt" > /dev/null; done
echo page > "$W/st/public_html/serve.php"; echo page > "$W/st_test/public_html/serve.php"; echo robots > "$W/st/public_html/robots.txt"; echo css > "$W/st/static_files/a.css"
echo ubuntu > "$W/index.html"
mkdir -p "$T/etc/apache2"/{sites-enabled,mods-enabled,conf-available,conf-enabled} "$T/le/live/s.test"
touch "$T/etc/apache2/mods-enabled/mpm_event.load"
sed -e "s|{{DOMAIN_NAME}}|s.test|g" -e "s|{{SITE_NAME}}|st|g" "$TOOLS/default_virtualhost.conf" > "$T/etc/apache2/sites-enabled/st.conf"
printf '<VirtualHost *:80>\n    DocumentRoot /var/www/html\n</VirtualHost>\n' > "$T/etc/apache2/sites-enabled/000-default.conf"
printf '<Directory /var/www/>\n    Options -Indexes +FollowSymLinks\n    AllowOverride None\n    Require all granted\n</Directory>\n' > "$T/etc/apache2/apache2.conf"

echo "=== the file housekeeping writes ==="
JOINERY_HOUSEKEEPING_ROOT="$T" bash "$TOOLS/host_housekeeping.sh" > "$T/hk.out" 2>&1
CONF="$T/etc/apache2/conf-enabled/joinery-site-folders.conf"
chk "closes the site's folder and its test site's, and not the folder of all sites" \
    "$(sed -n 's/^<Directory "\(.*\)">$/\1/p' "$CONF" 2>/dev/null | paste -sd ' ')" "/var/www/html/st /var/www/html/st_test"
[ -s "$CONF" ] || { tail -5 "$T/hk.out"; finish; }

openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj /CN=s.test \
    -keyout "$T/le/live/s.test/privkey.pem" -out "$T/le/live/s.test/fullchain.pem" 2>/dev/null
MODS=""
for m in mpm_event authz_core authz_host ssl rewrite headers alias dir mime env setenvif filter proxy proxy_fcgi socache_shmcb; do
    MODS+="LoadModule ${m}_module /usr/lib/apache2/modules/mod_${m}.so"$'\n'
done
up() {  # $1: the file, or nothing
    local try lo f; lo=$(cut -f1 /proc/sys/net/ipv4/ip_local_port_range); [ "$lo" -gt 3000 ] || lo=10000
    for try in 1 2 3 4 5; do
        P80=$((1024 + RANDOM % (lo - 1100))); P443=$((P80 + 1))
        {   printf 'ServerRoot "%s"\nServerName localhost\nPidFile %s/pid\nErrorLog %s/error.log\nMutex file:%s\n' "$T" "$T" "$T" "$T"
            printf '%sTypesConfig /etc/mime.types\nListen 127.0.0.1:%s\nListen 127.0.0.1:%s\n' "$MODS" "$P80" "$P443"
            for f in "$T/etc/apache2/apache2.conf" ${1:+"$1"} "$T/etc/apache2/sites-enabled/000-default.conf" "$T/etc/apache2/sites-enabled/st.conf"; do cat "$f"; done \
                | sed -e "s|/usr/bin/setpriv --reuid=www-data --regid=www-data --init-groups ||" -e "s|/var/www|$T/var/www|g" -e "s|/etc/letsencrypt|$T/le|g" -e "s|/etc/ssl/joinery|$T/ph|g" -e "s|\*:80>|*:$P80>|" -e "s|\*:443>|*:$P443>|"
        } > "$T/main.conf"
        /usr/sbin/apache2 -f "$T/main.conf" -k start 2> "$T/start.err" || continue
        for _ in $(seq 50); do [ -s "$T/pid" ] && curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$P80/" && return 0; sleep 0.1; done
        stop
    done
    return 1
}
at() { local h="$1" u; shift; for u in "$@"; do curl -s -o /dev/null --max-time 5 -H "Host: $h" -w '%{http_code} ' "http://127.0.0.1:$P80$u"; done | sed 's/ $//'; }
KEPT="/st/config/key /st/logs/error.log /st/backups/db.sql.gz /st/uploads/private.pdf /st/public_html_failed_1/old.txt /st_test/config/key"
site() { curl -sk --max-time 5 --resolve "s.test:$P443:127.0.0.1" -o "$T/body" -w '%{http_code}' "https://s.test:$P443$1"; echo " $(cat "$T/body")"; }

echo "=== without it ==="
up "" || { cat "$T/start.err"; chk "Apache starts" no yes; finish; }
chk "whoever asks by address is handed the site's keys, logs, backups and uploads" "$(at 192.0.2.9 $KEPT)" "200 200 200 200 200 200"
chk "the site answers its own name" "$(site /) / $(site /static_files/a.css)" "200 page / 200 css"
stop
echo "=== with it ==="
up "$CONF" || { cat "$T/start.err"; chk "Apache starts" no yes; finish; }
chk "each is refused" "$(at 192.0.2.9 $KEPT)" "403 403 403 403 403 403"
chk "so is the site's own name asked over plain http for one" "$(at s.test /../config/key /static_files/../config/key | tr ' ' '\n' | grep -c 200)" "0"
chk "the default site keeps its own page" "$(at 192.0.2.9 /)" "200"
chk "and the site answers as before" "$(site /) / $(site /any/page) / $(site /static_files/a.css)" "200 page / 200 page / 200 css"
finish
