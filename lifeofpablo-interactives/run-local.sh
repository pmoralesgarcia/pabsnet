#!/bin/sh
# Runs the interactives site and Studio on this computer, with the same STUDIO_* settings Docker
# Compose uses on the server, read from lifeofpablo-interactives/.env (ignored by git).
#
#   sh lifeofpablo-interactives/run-local.sh            then open http://localhost:8080/studio/
#   sh lifeofpablo-interactives/run-local.sh <command>  runs a command with those settings, from www/
#     e.g. sh lifeofpablo-interactives/run-local.sh php studio/bin/move-media-to-b2.php
#
# Stop the server with Ctrl-C.
here="$(cd "$(dirname "$0")" && pwd)"
cd "$here/www" || exit 1

# Read .env files the way Compose does: KEY=value lines, optional quotes, comments, and "$$" for a "$".
# Only STUDIO_* settings are used, and empty ones are skipped (Studio's defaults apply).
# First the repo's main .env (what Compose reads), then lifeofpablo-interactives/.env, which wins.
load_env() {
  [ -f "$1" ] || return 0
  while IFS= read -r line || [ -n "$line" ]; do
    line="${line#export }"
    case "$line" in STUDIO_*=*) ;; *) continue ;; esac
    key="${line%%=*}"
    val="${line#*=}"
    case "$val" in \"*\") val="${val#\"}"; val="${val%\"}" ;; \'*\') val="${val#\'}"; val="${val%\'}" ;; esac
    val="$(printf '%s' "$val" | sed 's/\$\$/$/g')"
    [ -n "$val" ] && export "$key=$val"
  done < "$1"
}
load_env "$here/../.env"
load_env "$here/.env"

if [ $# -gt 0 ]; then
  exec "$@"
fi

if [ ! -f studio/config.php ] && [ -z "$STUDIO_PASSWORD_HASH" ]; then
  echo "No Studio password yet. Either run:"
  echo "  php $here/www/studio/bin/set-password.php"
  echo "or put STUDIO_PASSWORD_HASH in $here/.env (write each \$ as \$\$, as for Compose)."
  exit 1
fi
case "$STUDIO_MEDIA_STORAGE" in
  s3) echo "Uploads go to Backblaze B2." ;;
  *) echo "Uploads stay in www/media on this computer. For B2, set STUDIO_MEDIA_STORAGE=s3, STUDIO_S3_KEY_ID and STUDIO_S3_SECRET in $here/.env (or the repo's main .env)." ;;
esac
PORT="${PORT:-8080}"
echo "Studio: http://localhost:$PORT/studio/   Site: http://localhost:$PORT/"
exec php -d upload_max_filesize=600M -d post_max_size=610M -d memory_limit=768M -d max_input_time=600 \
  -S "localhost:$PORT" studio/bin/router.php
