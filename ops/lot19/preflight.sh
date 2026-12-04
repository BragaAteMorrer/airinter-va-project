#!/usr/bin/env bash
# Read-only preflight; cache probe is temporary and uses a unique key.
set -euo pipefail
umask 077
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"
command -v php >/dev/null
command -v composer >/dev/null
command -v git >/dev/null
php -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);'
for service in promethee airinter-id; do
  (
    cd "$service"
    test -f .env
    test -f vendor/autoload.php
    test -w storage
    test -w bootstrap/cache
    composer check-platform-reqs --no-dev
    php artisan migrate:status --no-interaction
    php artisan tinker --execute='if (!app()->environment("production") || config("app.debug") || !config("app.key")) { throw new RuntimeException("Unsafe production configuration"); } if (parse_url(config("app.url"), PHP_URL_SCHEME) !== "https") { throw new RuntimeException("HTTPS required"); } Illuminate\\Support\\Facades\\DB::connection()->getPdo(); if (in_array(config("cache.default"), ["array", "null"], true)) { throw new RuntimeException("Persistent cache required"); } $key = "lot19:probe:".bin2hex(random_bytes(16)); try { Illuminate\\Support\\Facades\\Cache::put($key, "ok", 30); if (Illuminate\\Support\\Facades\\Cache::get($key) !== "ok") { throw new RuntimeException("Cache probe failed"); } } finally { Illuminate\\Support\\Facades\\Cache::forget($key); }'
  )
done
printf 'Preflight complete for %s\n' "$(git rev-parse HEAD)"
