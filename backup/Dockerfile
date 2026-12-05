# Use a slim Python base image for a smaller container
FROM python:3.11-slim

# Set timezone correctly
ENV TZ America/Los_Angeles 
RUN ln -snf /usr/share/zoneinfo/$TZ /etc/localtime && echo $TZ > /etc/timezone

# Install cron and other necessary packages
RUN apt-get update && \
    apt-get install -y cron nano && \
    rm -rf /var/lib/apt/lists/*

# Set the working directory
WORKDIR /app

# Copy the Python script and dependencies file
COPY ./backup/backup_script.py /app/
COPY ./backup/entrypoint.sh /app/

# Install Python dependencies
RUN pip install boto3

# Create the log file for cron
RUN touch /var/log/cron.log

# Set permissions and make the entrypoint script executable
RUN chmod +x /app/entrypoint.sh

# The entrypoint script will handle crontab setup and execution
ENTRYPOINT ["/app/entrypoint.sh"]
