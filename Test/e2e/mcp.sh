#!/usr/bin/env bash
# The MCP tools over real HTTP, on a throwaway Kanboard (PHP-FPM, SQLite) with McpServer and this plugin.
#
#   Test/e2e/mcp.sh [path to a McpServer 0.7.0 checkout]
#
# The container, its volume and its port (127.0.0.1, 18200-18299) are this run's own and are removed afterwards. Both
# plugins are mounted read-only. KB_IMAGE overrides the Kanboard image (1.2.49 or later, for McpServer).
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
plugin="$(cd "$here/../.." && pwd)"
mcp="$(cd "${1:-$plugin/../McpServer}" && pwd)"
image="${KB_IMAGE:-kanboard/kanboard:v1.2.58@sha256:51a912ecd3b6df0cca2cfb521edb2cb92462c59fff427a4938465178b1f54d19}"
name="lifeboat-mcp-e2e-$$"
grep -q mcpServerAfterResponse "$mcp/Controller/McpController.php" || { echo "McpServer at $mcp has no after-response hook (0.7.0)" >&2; exit 2; }

cleanup() {
  docker rm -f "$name" >/dev/null 2>&1 || true
  docker volume rm "$name" >/dev/null 2>&1 || true
}
trap cleanup EXIT
docker volume create "$name" >/dev/null

# The stock entrypoint also chowns the plugins, which are mounted read-only here.
start='openssl req -x509 -nodes -newkey rsa:2048 -keyout /etc/nginx/ssl/kanboard.key -out /etc/nginx/ssl/kanboard.crt -subj /CN=localhost 2>/dev/null
chown -R nginx:nginx /var/www/app/data
exec /usr/bin/s6-svscan /etc/services.d'
port=
for try in $(shuf -i 18200-18299 -n 20); do
  if docker run -d --name "$name" --cpus 2 --memory 1g -p "127.0.0.1:$try:80" -v "$name:/var/www/app/data" \
      -v "$plugin:/var/www/app/plugins/Lifeboat:ro" -v "$mcp:/var/www/app/plugins/McpServer:ro" \
      --entrypoint /bin/sh "$image" -c "$start" >/dev/null 2>"/tmp/$name.err"; then
    port=$try
    break
  fi
  docker rm -f "$name" >/dev/null 2>&1 || true
done
[[ -n "$port" ]] || { cat "/tmp/$name.err" >&2; rm -f "/tmp/$name.err"; exit 1; }
rm -f "/tmp/$name.err"
for _ in $(seq 1 120); do
  curl -fs "http://127.0.0.1:$port/mcp/health" 2>/dev/null | grep -q '"status":"ok"' && break
  sleep 0.5
done
curl -fsS "http://127.0.0.1:$port/mcp/health" >/dev/null

status=0
docker exec -i -u nginx -w /var/www/app "$name" php < "$here/mcp-seed.php" | E2E_NAME="$name" E2E_PORT="$port" node "$here/mcp.mjs" || status=$?
[[ $status == 0 ]] || docker logs "$name" 2>&1 | grep -v 'GET\|POST' | tail -20 >&2
exit "$status"
