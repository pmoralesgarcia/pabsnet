#!/bin/bash

# Define the cron schedule using the CRON_SCHEDULE environment variable.
CRON_SCHEDULE=${CRON_SCHEDULE:-"0 2 * * *"} 

# The command to run the Python script
BACKUP_COMMAND="/usr/local/bin/python /app/backup_script.py >> /var/log/cron.log 2>&1"

# Create the crontab file using the defined schedule and command
echo "$CRON_SCHEDULE $BACKUP_COMMAND" | crontab -

echo "Cron schedule set: $CRON_SCHEDULE"
echo "Starting cron daemon in the foreground..."

# Start cron in the foreground. -f prevents it from backgrounding.
cron -f
