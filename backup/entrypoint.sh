#!/bin/bash
set -euo pipefail

# "now" runs one backup and exits: docker compose run --rm backup now
if [ "${1:-}" = "now" ]; then
  exec /usr/local/bin/python /app/backup_script.py
fi

CRON_SCHEDULE=${CRON_SCHEDULE:-"0 2 * * *"}

# cron starts jobs with an empty environment, so save this container's
# variables (B2 keys, database passwords) for the job to load.
# POSIX mode writes "export NAME=..." lines, which cron's /bin/sh can read.
(set -o posix; export -p) | grep -v -E '^export (HOME|PWD|OLDPWD|SHLVL|HOSTNAME|_)=' > /app/env.sh
chmod 600 /app/env.sh

# Send the job's output to the container's own output, so it shows in docker logs.
echo "$CRON_SCHEDULE . /app/env.sh; /usr/local/bin/python /app/backup_script.py > /proc/1/fd/1 2> /proc/1/fd/2" | crontab -

echo "Backup schedule: $CRON_SCHEDULE ($TZ)"

if [ "${RUN_ON_START:-false}" = "true" ]; then
  echo "RUN_ON_START is set: running a backup now."
  /usr/local/bin/python /app/backup_script.py || echo "Startup backup failed; the schedule still runs."
fi

# Run cron in the foreground as the container's main process.
exec cron -f
