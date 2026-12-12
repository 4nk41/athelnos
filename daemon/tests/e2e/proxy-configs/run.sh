#!/usr/bin/env bash
# Loads a scaled app's site, as the daemon writes it for each proxy, in the
# real proxy: nginx, Apache (Debian's, with the modules the install and an
# app's first copies turn on), Caddy and Traefik, each in Docker. Every mode
# is written (HTTPS with and without a certificate, behind a tunnel, plain
# HTTP, site switches, maintenance), with traffic logs on. Each proxy's own
# check must pass, then the proxy is started and requests to the plain HTTP
# site must reach all three copies.
#
#   make proxy-configs
#
# Needs: docker, cargo and openssl. Everything it starts is removed when it
# exits.
set -uo pipefail

cd "$(dirname "$0")/../../.."
ROOT=$PWD
OUT=$ROOT/target-linux/proxy-configs
# Multiple checkouts may share the same Docker daemon. Scope teardown to this run.
prefix="pc-$(openssl rand -hex 12)" || exit 1
B=$prefix-backends
NGINX_IMAGE=nginx:1.27
DEBIAN_IMAGE=debian:bookworm
CADDY_IMAGE=caddy:2
TRAEFIK_IMAGE=traefik:v3
PY_IMAGE=python:3-slim

cleanup() {
    docker rm -f $B "$prefix-nginx" "$prefix-apache" "$prefix-caddy" "$prefix-traefik" >/dev/null 2>&1
    return 0
}
trap cleanup EXIT INT TERM

say() { printf '%s\n' "$*"; }
failed=0
result() { # name status
    if [ "$2" = 0 ]; then say "  PASS  $1"; else say "  FAIL  $1"; failed=1; fi
}

rm -rf "$OUT" && mkdir -p "$OUT"
say "== writing the sites"
ATHELNOS_SCALED_SITES=$OUT cargo test -q -p daemon-deploy --lib -- \
    --ignored --exact proxy::tests::scaled_sites_for_the_real_proxies >"$OUT/cargo.log" 2>&1 \
    || { cat "$OUT/cargo.log"; exit 1; }
for d in "$OUT"/*/live/*/; do
    openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=acme.test" \
        -keyout "$d/privkey.pem" -out "$d/fullchain.pem" >/dev/null 2>&1 || exit 1
done
chmod -R a+rX "$OUT"
ls "$OUT"/*/athelnos.d

# Three copies of an app on 127.0.0.1:4123 to 4125, each answering with its
# port. Each proxy shares their network, so 127.0.0.1 is theirs too.
docker run -d -q --name $B $PY_IMAGE python3 -c '
import http.server, threading
def serve(port):
    class H(http.server.BaseHTTPRequestHandler):
        def do_GET(self):
            body = str(port).encode()
            self.send_response(200); self.send_header("Content-Length", str(len(body))); self.end_headers(); self.wfile.write(body)
        def log_message(self, *a): pass
    http.server.ThreadingHTTPServer(("127.0.0.1", port), H).serve_forever()
for p in (4123, 4124, 4125): threading.Thread(target=serve, args=(p,), daemon=True).start()
threading.Event().wait()
' >/dev/null || exit 1

# The copies that answered 9 requests to the plain HTTP site.
answered() {
    docker exec $B python3 -c '
import urllib.request
seen = set()
for _ in range(9):
    r = urllib.request.Request("http://127.0.0.1/", headers={"Host": "plain.acme.test"})
    seen.add(urllib.request.urlopen(r, timeout=5).read().decode())
print(" ".join(sorted(seen)))
'
}
all_answered() { # proxy
    local got
    for _ in $(seq 20); do
        got=$(answered 2>&1) && [ "$got" = "4123 4124 4125" ] && break
        sleep 1
    done
    say "  $1 sent requests to: $got"
    [ "$got" = "4123 4124 4125" ]
}
run() { # name image args...
    local name=$1 image=$2; shift 2
    docker run -d -q --name "$name" --network container:$B -v "$OUT:$OUT" "$image" "$@" >/dev/null
}

say ""
say "== nginx ($NGINX_IMAGE)"
cat >"$OUT/nginx/load.conf" <<EOF
include $OUT/nginx/athelnos.d/*.conf;
EOF
run "$prefix-nginx" $NGINX_IMAGE sh -c "mkdir -p /var/lib/athelnos-acme && cp $OUT/nginx/load.conf /etc/nginx/conf.d/default.conf && exec nginx -g 'daemon off;'"
sleep 1
docker exec "$prefix-nginx" nginx -t 2>&1 | tee "$OUT/nginx.out"
result "nginx -t" "${PIPESTATUS[0]}"
all_answered nginx; result "nginx shares requests between the copies" $?
docker logs "$prefix-nginx" 2>&1 | grep -iE "emerg|error" | head
docker rm -f "$prefix-nginx" >/dev/null

say ""
say "== Apache ($DEBIAN_IMAGE, apache2 from apt)"
run "$prefix-apache" $DEBIAN_IMAGE sleep infinity
docker exec "$prefix-apache" sh -c "
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq && apt-get install -y -qq apache2 >/dev/null 2>&1 || exit 1
    a2enmod -q proxy proxy_balancer lbmethod_byrequests slotmem_shm proxy_http proxy_wstunnel headers rewrite ssl
    mkdir -p /var/lib/athelnos-acme
    echo 'ServerName localhost' >>/etc/apache2/apache2.conf
    echo 'IncludeOptional $OUT/apache/athelnos.d/*.conf' >>/etc/apache2/apache2.conf
    apache2 -v | head -1
" || { say "Apache didn't install"; failed=1; }
docker exec "$prefix-apache" apache2ctl configtest 2>&1 | tee "$OUT/apache.out"
result "apache2ctl configtest" "${PIPESTATUS[0]}"
docker exec "$prefix-apache" apache2ctl start 2>&1
all_answered Apache; result "Apache shares requests between the copies" $?
docker exec "$prefix-apache" sh -c "grep -iE 'emerg|error' /var/log/apache2/error.log | head"
docker rm -f "$prefix-apache" >/dev/null

say ""
say "== Caddy ($CADDY_IMAGE)"
cat >"$OUT/caddy/Caddyfile" <<EOF
{
	local_certs
	skip_install_trust
}
import $OUT/caddy/athelnos.d/*.caddy
EOF
run "$prefix-caddy" $CADDY_IMAGE caddy run --config "$OUT/caddy/Caddyfile" --adapter caddyfile
docker exec "$prefix-caddy" caddy validate --config "$OUT/caddy/Caddyfile" --adapter caddyfile 2>&1 | tail -3 | tee "$OUT/caddy.out"
result "caddy validate" "${PIPESTATUS[0]}"
all_answered Caddy; result "Caddy shares requests between the copies" $?
docker rm -f "$prefix-caddy" >/dev/null

say ""
say "== Traefik ($TRAEFIK_IMAGE, file provider)"
run "$prefix-traefik" $TRAEFIK_IMAGE \
    --entryPoints.web.address=:80 --entryPoints.websecure.address=:443 \
    --certificatesResolvers.athelnos.acme.storage=/tmp/acme.json \
    --certificatesResolvers.athelnos.acme.httpChallenge.entryPoint=web \
    --certificatesResolvers.athelnos.acme.caServer=https://127.0.0.1:1/directory \
    --providers.file.directory="$OUT/traefik/athelnos.d" --providers.file.watch=true \
    --api.insecure=true --log.level=INFO
all_answered Traefik; result "Traefik shares requests between the copies" $?
docker exec $B python3 -c '
import json, urllib.request
routers = json.load(urllib.request.urlopen("http://127.0.0.1:8080/api/http/routers"))
services = json.load(urllib.request.urlopen("http://127.0.0.1:8080/api/http/services"))
bad = [r["name"] + ": " + "; ".join(r.get("error", [])) for r in routers + services if r.get("status") != "enabled"]
ours = [s for s in services if s["name"].startswith("athelnos-")]
print(len(routers), "routers and", len(services), "services loaded;", len(ours), "of ours, servers:",
      sorted({len(s["loadBalancer"]["servers"]) for s in ours if "loadBalancer" in s}))
for b in bad: print("  not enabled:", b)
raise SystemExit(1 if bad or not ours else 0)
' 2>&1 | tee "$OUT/traefik.out"
result "Traefik loads every router and service" "${PIPESTATUS[0]}"
# Certificate errors are expected: there's no ACME server here.
docker logs "$prefix-traefik" 2>&1 | grep -i "level=error\|ERR" | grep -viE "acme|certificate|resolver" | head
docker rm -f "$prefix-traefik" >/dev/null

say ""
if [ $failed = 0 ]; then say "every proxy loaded the scaled sites"; else say "a proxy failed"; fi
exit $failed
