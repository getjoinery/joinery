#!/bin/bash
# @joinery-test
# name: site_vhost_redirect
# tier: safe
# parallel: true
# env: any
# needs: []
# timeout: 60
# covers: [maintenance_scripts/install_tools/default_virtualhost.conf]
#
# default_virtualhost.conf in a real Apache of this gate's own: what an http
# request is answered with once the site has a certificate.
#
#   - a page goes to https at its own address, with its own query string;
#   - a certificate challenge is answered on http, whether or not its file is
#     there: every address passes through the route rewrite to serve.php, and
#     what comes back from it is never redirected;
#   - www sends a challenge to the apex over http, and a page over https;
#   - with no certificate nothing is redirected;
#   - an address reaches the router whatever is encoded in it.
#
# serve.php is a plain file here: what matters is which address Apache sends
# where, not what the router then says. Nothing of this machine's Apache is
# read or changed.

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
TPL="$ROOT/maintenance_scripts/install_tools/default_virtualhost.conf"
T=$(mktemp -d)
stop() { [ -s "$T/pid" ] && kill "$(cat "$T/pid")" 2>/dev/null; for _ in $(seq 50); do [ -e "$T/pid" ] || break; sleep 0.1; done; }
trap 'stop; rm -rf "${T:?}"' EXIT
passed=0; failed=0
chk() {
    if [ "$2" = "$3" ]; then echo "  PASS: $1"; passed=$((passed+1))
    else echo "  FAIL: $1 (got '$2', want '$3')"; failed=$((failed+1)); fi
}
finish() { echo "site_vhost_redirect gate: $passed passed, $failed failed"; [ "$failed" = 0 ]; exit; }

W="$T/www/st/public_html"
mkdir -p "$W/.well-known/acme-challenge" "$T/www/st/logs" "$T/www/st_test/public_html" "$T/www/st_test/logs" "$T/le/live/s.test"
echo ROUTER > "$W/serve.php"; echo ROUTER > "$T/www/st_test/public_html/serve.php"
echo tok > "$W/.well-known/acme-challenge/tok"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj /CN=s.test \
    -keyout "$T/le/live/s.test/privkey.pem" -out "$T/le/live/s.test/fullchain.pem" 2>/dev/null

MODS=""
for m in mpm_event authz_core authz_host ssl rewrite headers alias dir mime env setenvif filter proxy proxy_fcgi socache_shmcb; do
    MODS+="LoadModule ${m}_module /usr/lib/apache2/modules/mod_${m}.so"$'\n'
done

up() {  # ports below the kernel's own range; another pick when one is taken
    local try lo; lo=$(cut -f1 /proc/sys/net/ipv4/ip_local_port_range); [ "$lo" -gt 3000 ] || lo=10000
    for try in 1 2 3 4 5; do
        P80=$((1024 + RANDOM % (lo - 1100))); P443=$((P80 + 1))
        sed -e "s|{{DOMAIN_NAME}}|s.test|g" -e "s|{{SITE_NAME}}|st|g" -e "s|/var/www/html|$T/www|g" \
            -e "s|/etc/letsencrypt|$T/le|g" -e "s|/etc/ssl/joinery|$T/ph|g" \
            -e "s|/usr/bin/setpriv --reuid=www-data --regid=www-data --init-groups ||" \
            -e "s|\*:80>|*:$P80>|" -e "s|\*:443>|*:$P443>|" "$TPL" > "$T/site.conf"
        cat > "$T/main.conf" <<EOF
ServerRoot "$T"
ServerName localhost
PidFile $T/pid
ErrorLog $T/error.log
Mutex file:$T
${MODS}TypesConfig /etc/mime.types
Listen 127.0.0.1:$P80
Listen 127.0.0.1:$P443
Include $T/site.conf
EOF
        /usr/sbin/apache2 -f "$T/main.conf" -k start 2> "$T/start.err" || continue
        for _ in $(seq 50); do [ -s "$T/pid" ] && curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$P80/" && return 0; sleep 0.1; done
        stop
    done
    return 1
}
ask() { curl -s -o "$T/body" -w '%{http_code} %{redirect_url}' --max-time 5 -H "Host: $1" "${@:3}" "http://127.0.0.1:$P80$2"; }

if ! up; then chk "Apache runs the rendered vhost" "$(head -c 400 "$T/start.err" "$T/error.log" 2>/dev/null)" ""; finish; fi

echo "=== a site with a certificate ==="
chk "a page goes to https" "$(ask s.test /about)" "308 https://s.test/about"
chk "with its own query string and nothing of the router's" "$(ask s.test '/about?a=1')" "308 https://s.test/about?a=1"
chk "a challenge whose file is there is answered on http" "$(ask s.test /.well-known/acme-challenge/tok)" "200 "
chk "a challenge whose file is not there is too" "$(ask s.test /.well-known/acme-challenge/none)" "200 "
chk "  by the site, not Apache" "$(cat "$T/body")" "ROUTER"
chk "another address under .well-known is redirected as any page" "$(ask s.test /.well-known/x)" "308 https://s.test/.well-known/x"
chk "asking for the router by name is redirected too" "$(ask s.test '/serve.php?__route=about')" "308 https://s.test/serve.php?__route=about"
chk "a visitor a proxy already took over https is not redirected" "$(ask s.test /about -H 'X-Forwarded-Proto: https')" "200 "
chk "www sends a challenge to the apex over http" "$(ask www.s.test /.well-known/acme-challenge/tok)" "308 http://s.test/.well-known/acme-challenge/tok"
chk "  and a page over https" "$(ask www.s.test /about)" "308 https://s.test/about"

echo "=== a site with none ==="
stop; rm -rf "${T:?}/le/live/s.test"
if up; then
    chk "a page is answered on http" "$(ask s.test /about)" "200 "
    for a in '/a%20b' '/a+b' '/a%2Fb' '/tag/a%2Bb' '/a%3Fb' '/a%26b%3Dc' '/a%25b' '/a%7fb' '/a%0ab' '/caf%C3%A9' '/a%20b?q=c%20d'; do
        chk "$a reaches the router" "$(ask s.test "$a" --path-as-is) $(cat "$T/body")" "200  ROUTER"
    done
else chk "Apache runs it with no certificate" "$(cat "$T/start.err")" ""; fi
finish
